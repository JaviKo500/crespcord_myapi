<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.request.inc';
require_once __DIR__ . '/../../includes/myapi.response.inc';
require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.token.inc';
require_once __DIR__ . '/../../includes/myapi.auth.inc';
require_once __DIR__ . '/../../includes/myapi.user.inc';
require_once __DIR__ . '/../../includes/myapi.unit_access.inc';
require_once __DIR__ . '/../../includes/myapi.reservation_query.inc';
require_once __DIR__ . '/../../resources/reservation.resource.inc';
require_once __DIR__ . '/../../includes/myapi.reservation_calendar.inc';
require_once __DIR__ . '/../../includes/myapi.claims_common.inc';
require_once __DIR__ . '/../../includes/myapi.claim_query.inc';
require_once __DIR__ . '/../../includes/myapi.claims_admin.inc';
require_once __DIR__ . '/../../includes/myapi.payment_workflow.inc';
require_once __DIR__ . '/../../includes/myapi.payments_admin.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.payment_billing.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_issue.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipts_admin.inc';
require_once __DIR__ . '/../../includes/myapi.mail.inc';
require_once __DIR__ . '/../../includes/myapi.condominium_receipt.inc';

/**
 * Unit tests for the back-office payment receipts list (SPEC 146):
 * includes/myapi.payment_receipts_admin.inc.
 *
 * Same division of labour as PaymentsAdminPageTest, the page it is modelled
 * on: everything that DECIDES something — which filter applies, what the
 * needle of the user filter is, what a cell says — is a pure helper and is
 * tested here. The page, the filter form and the query only assemble those
 * pieces around Drupal, so they are not.
 *
 * Two cases here are worth more than they look:
 *
 *  - testTheSnapshotNeedleIsTheJsonEncodedText(). billing_snapshot stores
 *    'Muñoz' with its 'ñ' escaped; a needle that is not encoded the same way
 *    finds nothing, and nothing fails — the filter just looks empty.
 *  - testABrokenSnapshotIsADashAndNotAnError(). The snapshot is free JSON in
 *    a text column; one bad row must cost one cell, not the whole page.
 */
class PaymentReceiptsAdminPageTest extends TestCase {

  private $options = [12 => 'Edificio El Sáuco', 14 => 'Torres del Río'];

  /** Files created by storePdf(), removed by reset(). */
  private $tempFiles = [];

  protected function setUp(): void {
    $this->reset();
  }

  protected function tearDown(): void {
    $this->reset();
  }

  private function reset() {
    myapi_test_db_seed();
    myapi_test_static_reset();
    myapi_test_node_seed();
    myapi_test_file_seed();
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_node_access'] = [];
    $GLOBALS['myapi_test_node_access_calls'] = [];
    unset($GLOBALS['myapi_test_node_access_default'], $GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_messages'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_locks'] = [];
    $GLOBALS['myapi_test_locks_taken'] = [];
    $GLOBALS['myapi_test_lock_log'] = [];
    $GLOBALS['myapi_test_form_errors'] = [];
    $GLOBALS['myapi_test_realpath_map'] = [];
    myapi_test_queue_reset();
    unset($GLOBALS['user']);
    foreach ($this->tempFiles as $path) {
      @unlink($path);
    }
    $this->tempFiles = [];
    $_GET = [];
  }

  /**
   * One row of the list query, with every join resolved.
   */
  private function row(array $overrides = []) {
    return (object) ($overrides + [
      'id'                => 31,
      'number'            => 277,
      'version'           => 1,
      'status'            => 'generated',
      'created'           => mktime(9, 5, 0, 12, 3, 2026),
      'pdf_fid'           => 900,
      'payment_nid'       => 5012,
      'billing_snapshot'  => json_encode([
        'first_name'      => 'María',
        'last_name'       => 'Muñoz',
        'document_number' => '0102030405',
        'email'           => 'maria@example.com',
        'address'         => 'Av. Solano 1-23',
        'phone'           => '0991234567',
      ]),
      'condominium_title' => 'Edificio El Sáuco',
      'payment_id'        => 5012,
      'reference'         => 'ABC-9',
      'unit_name'         => 'Torre B 302',
      'unit_title'        => 'vivienda-302',
    ]);
  }

  /* -------------------------------------------------------------------------
   * The status catalogue.
   * ---------------------------------------------------------------------- */

  /**
   * The keys are spelled out instead of read from the constants: the catalogue
   * must follow the stored values, and this is what notices a sixth one.
   */
  public function testTheFiveStatusesHaveALabel() {
    $this->assertSame([
      'pending'    => 'Pendiente',
      'generated'  => 'Generado',
      'failed'     => 'Fallido',
      'voided'     => 'Anulado',
      'superseded' => 'Reemplazado',
    ], myapi_payment_receipts_admin_status_options());

    $this->assertSame('Anulado', myapi_payment_receipts_admin_status_label('voided'));
  }

  public function testAnUnknownStatusPrintsRaw() {
    $this->assertSame('archived', myapi_payment_receipts_admin_status_label('archived'));
    $this->assertSame('&lt;b&gt;', myapi_payment_receipts_admin_status_label('<b>'));
    $this->assertSame('—', myapi_payment_receipts_admin_status_label(NULL));
  }

  /* -------------------------------------------------------------------------
   * The GET filters.
   * ---------------------------------------------------------------------- */

  public function testTheValidFiltersPassThrough() {
    $_GET = [
      'payment'     => ' ABC-9 ',
      'number'      => '277',
      'condominium' => '12',
      'unit'        => '  Torre B 302 ',
      'user'        => ' Muñoz',
      'status'      => 'voided',
      'date_from'   => '2026-11-01',
      'date_to'     => '2026-11-30',
    ];

    $this->assertSame([
      'payment'     => 'ABC-9',
      'number'      => 277,
      'condominium' => 12,
      'unit'        => 'Torre B 302',
      'user'        => 'Muñoz',
      'status'      => 'voided',
      'date_from'   => '2026-11-01',
      'date_to'     => '2026-11-30',
    ], myapi_payment_receipts_admin_list_filters($this->options), 'the ids are ints, the texts are trimmed');
  }

  /**
   * No default range (decision 13): a first load filters nothing at all.
   */
  public function testNoParametersMeanNoFilters() {
    foreach (myapi_payment_receipts_admin_list_filters($this->options) as $key => $value) {
      $this->assertNull($value, $key);
    }
  }

  /**
   * Nothing ever fails: every malformed value is "no filter".
   */
  public function testEveryMalformedFilterFallsBackToNoFilter() {
    $_GET = [
      'payment'     => '   ',
      'number'      => '-1',
      'condominium' => '99',
      'unit'        => '',
      'user'        => str_repeat('a', 65),
      'status'      => 'xyz',
      'date_from'   => '2026-02-30',
      'date_to'     => '30/11/2026',
    ];

    foreach (myapi_payment_receipts_admin_list_filters($this->options) as $key => $value) {
      $this->assertNull($value, $key);
    }

    $_GET = ['number' => 'abc', 'condominium' => 'abc'];
    $filters = myapi_payment_receipts_admin_list_filters($this->options);
    $this->assertNull($filters['number']);
    $this->assertNull($filters['condominium']);
  }

  /**
   * ?status[]=voided and friends: an array never reaches a string function.
   */
  public function testArrayFiltersAreIgnoredWithoutAFatal() {
    $_GET = [
      'payment'     => ['123'],
      'number'      => ['277'],
      'condominium' => ['12'],
      'unit'        => ['x'],
      'user'        => ['x'],
      'status'      => ['voided'],
      'date_from'   => ['2026-11-01'],
      'date_to'     => ['2026-11-30'],
    ];

    foreach (myapi_payment_receipts_admin_list_filters($this->options) as $key => $value) {
      $this->assertNull($value, $key);
    }
  }

  /**
   * The status is matched against the five keys, case and all.
   */
  public function testTheStatusMustBeOneOfTheFiveKeys() {
    foreach (['pending', 'generated', 'failed', 'voided', 'superseded'] as $status) {
      $_GET = ['status' => $status];
      $this->assertSame($status, myapi_payment_receipts_admin_list_filters($this->options)['status']);
    }

    $_GET = ['status' => 'VOIDED'];
    $this->assertNull(myapi_payment_receipts_admin_list_filters($this->options)['status']);
  }

  public function testTheTwoDateBoundsAreIndependent() {
    $_GET = ['date_from' => '2026-01-01'];
    $filters = myapi_payment_receipts_admin_list_filters($this->options);
    $this->assertSame('2026-01-01', $filters['date_from']);
    $this->assertNull($filters['date_to']);

    $_GET = ['date_from' => '', 'date_to' => '2026-01-31'];
    $filters = myapi_payment_receipts_admin_list_filters($this->options);
    $this->assertNull($filters['date_from']);
    $this->assertSame('2026-01-31', $filters['date_to']);
  }

  /**
   * Trimmed, 1–64 characters, counted as characters and not bytes: 64 'ñ' are
   * 128 bytes and still a valid filter.
   */
  public function testTheTextFiltersAreTrimmedAndAcceptUpToSixtyFourCharacters() {
    $this->assertSame('a', myapi_payment_receipts_admin_text_filter(' a '));
    $this->assertSame(str_repeat('ñ', 64), myapi_payment_receipts_admin_text_filter(str_repeat('ñ', 64)));
    $this->assertSame(str_repeat('a', 64), myapi_payment_receipts_admin_text_filter('  ' . str_repeat('a', 64) . "\t"));
    $this->assertNull(myapi_payment_receipts_admin_text_filter(str_repeat('a', 65)));
    $this->assertNull(myapi_payment_receipts_admin_text_filter(''));
    $this->assertNull(myapi_payment_receipts_admin_text_filter(" \t "));
    $this->assertNull(myapi_payment_receipts_admin_text_filter(NULL));
    $this->assertNull(myapi_payment_receipts_admin_text_filter(['a']));
  }

  /**
   * One box, two searches (decision 8): a number is also a nid, anything else
   * is only a reference.
   */
  public function testANumericPaymentFilterIsAlsoANid() {
    $this->assertSame(123, myapi_payment_receipts_admin_payment_nid('123'));
    $this->assertNull(myapi_payment_receipts_admin_payment_nid('ABC-9'));
    $this->assertNull(myapi_payment_receipts_admin_payment_nid('0'));
    $this->assertNull(myapi_payment_receipts_admin_payment_nid('12.5'));
    $this->assertNull(myapi_payment_receipts_admin_payment_nid(NULL));
  }

  /* -------------------------------------------------------------------------
   * The user filter's needle (decision 11).
   * ---------------------------------------------------------------------- */

  /**
   * The needle is the text as drupal_json_encode() stores it, without the
   * quotes — checked against a snapshot encoded the way the emission does.
   */
  public function testTheSnapshotNeedleIsTheJsonEncodedText() {
    $needle = myapi_payment_receipts_admin_snapshot_needle('Muñoz');

    $this->assertSame('Mu\\u00f1oz', $needle);
    $this->assertStringContainsString($needle, drupal_json_encode(['last_name' => 'Muñoz']));
    $this->assertSame('Cordero', myapi_payment_receipts_admin_snapshot_needle('Cordero'));
  }

  /**
   * A typed '%' or '_' is searched as itself.
   */
  public function testTypedWildcardsAreSearchedLiterally() {
    $this->assertSame('%50\%\_x%', myapi_payment_receipts_admin_like('50%_x'));
  }

  /**
   * The snapshot is searched with a pattern that can only match INSIDE A
   * VALUE: it starts at the ':"' that opens one and walks whole JSON
   * characters up to the needle, which is matched literally.
   */
  public function testTheSnapshotPatternIsAnchoredToAValue() {
    $json = drupal_json_encode(['first_name' => 'María', 'last_name' => 'Muñoz', 'address' => 'Av. 10 de Agosto (N1-23)']);
    $matches = function ($text) use ($json) {
      return preg_match('~' . myapi_payment_receipts_admin_snapshot_pattern($text) . '~i', $json) === 1;
    };

    foreach (['Muñoz', 'muñoz', 'Mar', 'ría', 'Agosto', '(N1-23)', 'Av.', '10'] as $text) {
      $this->assertTrue($matches($text), $text);
    }
    // The keys, the punctuation of the JSON and the inside of a \uXXXX escape
    // are not values.
    foreach (['name', 'first', 'last_name', 'address', 'u00', '00f1', 'f1o', '":"', ',', 'Av*', 'Av.1'] as $text) {
      $this->assertFalse($matches($text), $text);
    }
  }

  /**
   * Text that cannot be encoded has no pattern, instead of one that matches
   * every row.
   */
  public function testInvalidUtf8HasNoSnapshotPattern() {
    $this->assertSame('', myapi_payment_receipts_admin_snapshot_needle("\xFF"));
    $this->assertNull(myapi_payment_receipts_admin_snapshot_pattern("\xFF"));
    $this->assertNull(myapi_payment_receipts_admin_snapshot_pattern(''));
  }

  /**
   * And it never gets that far from the URL: invalid UTF-8 is no filter.
   */
  public function testInvalidUtf8IsNoFilter() {
    $this->assertNull(myapi_payment_receipts_admin_text_filter("\xFF"));
    $this->assertNull(myapi_payment_receipts_admin_text_filter("Mu\xF1oz"));

    $_GET = ['payment' => "\xFF", 'unit' => "a\xC3", 'user' => "\xFF\xFE"];
    $filters = myapi_payment_receipts_admin_list_filters($this->options);
    $this->assertNull($filters['payment']);
    $this->assertNull($filters['unit']);
    $this->assertNull($filters['user']);
  }

  /* -------------------------------------------------------------------------
   * The billing snapshot.
   * ---------------------------------------------------------------------- */

  public function testTheSnapshotAnswersItsSixValues() {
    $this->assertSame([
      'first_name'      => 'María',
      'last_name'       => 'Muñoz',
      'document_number' => '0102030405',
      'email'           => 'maria@example.com',
      'address'         => 'Av. Solano 1-23',
      'phone'           => '0991234567',
    ], myapi_payment_receipts_admin_snapshot($this->row()->billing_snapshot));
  }

  /**
   * A missing or non-scalar key is an empty string, never a notice.
   */
  public function testAPartialSnapshotIsFilledWithEmptyStrings() {
    $snapshot = myapi_payment_receipts_admin_snapshot('{"first_name":"Ana","phone":["x"]}');

    $this->assertSame('Ana', $snapshot['first_name']);
    $this->assertSame('', $snapshot['last_name']);
    $this->assertSame('', $snapshot['phone']);
    $this->assertCount(6, $snapshot);
  }

  public function testABrokenSnapshotIsNull() {
    foreach (['', 'not json', '"a string"', '12', 'null', NULL] as $json) {
      $this->assertNull(myapi_payment_receipts_admin_snapshot($json), var_export($json, TRUE));
    }
  }

  public function testBilledToIsTheNameAndTheDocument() {
    $snapshot = myapi_payment_receipts_admin_snapshot($this->row()->billing_snapshot);
    $this->assertSame('María Muñoz (0102030405)', myapi_payment_receipts_admin_billed_to($snapshot));

    $this->assertSame('María Muñoz', myapi_payment_receipts_admin_billed_to(['document_number' => ''] + $snapshot));
    $this->assertSame('0102030405', myapi_payment_receipts_admin_billed_to(['first_name' => '', 'last_name' => ''] + $snapshot));
    $this->assertNull(myapi_payment_receipts_admin_billed_to(myapi_payment_receipts_admin_snapshot('{}')));
    $this->assertNull(myapi_payment_receipts_admin_billed_to(NULL));
  }

  /* -------------------------------------------------------------------------
   * The table.
   * ---------------------------------------------------------------------- */

  public function testTheHeaderHasTheNineColumnsInOrder() {
    $this->assertSame(
      ['Número', 'Versión', 'Estado', 'Emitido', 'Condominio', 'Vivienda', 'Pago', 'Facturado a', 'PDF'],
      myapi_payment_receipts_admin_table_header()
    );
  }

  public function testARowCarriesTheNineCells() {
    $rows = myapi_payment_receipts_admin_table_rows([$this->row()]);

    $this->assertSame([[
      '<a href="/admin/content/payment-receipts/31">000277</a>',
      '1',
      'Generado',
      '03/12/2026 09:05',
      'Edificio El Sáuco',
      'Torre B 302',
      '#5012 · ABC-9',
      'María Muñoz (0102030405)',
      'Sí',
    ]], $rows);
  }

  /**
   * The unit falls back to the node title, the payment to its bare nid, and a
   * receipt without pdf_fid says 'No'.
   */
  public function testTheCellsFallBack() {
    $cells = myapi_payment_receipts_admin_table_rows([
      $this->row(['unit_name' => NULL, 'reference' => NULL, 'pdf_fid' => NULL, 'version' => 2, 'status' => 'pending']),
    ])[0];

    $this->assertSame('2', $cells[1]);
    $this->assertSame('Pendiente', $cells[2]);
    $this->assertSame('vivienda-302', $cells[5]);
    $this->assertSame('#5012', $cells[6]);
    $this->assertSame('No', $cells[8]);
  }

  /**
   * Every join is LEFT: a receipt whose payment, unit or condominium is gone
   * keeps its row.
   */
  public function testAReceiptWithoutPaymentUnitOrCondominiumKeepsItsRow() {
    $cells = myapi_payment_receipts_admin_table_rows([
      $this->row([
        'condominium_title' => NULL,
        'payment_id'        => NULL,
        'reference'         => NULL,
        'unit_name'         => NULL,
        'unit_title'        => NULL,
      ]),
    ])[0];

    $this->assertSame('—', $cells[4]);
    $this->assertSame('—', $cells[5]);
    $this->assertSame('Pago eliminado (#5012)', $cells[6]);
  }

  public function testABrokenSnapshotIsADashAndNotAnError() {
    foreach (['{broken', '', NULL] as $json) {
      $cells = myapi_payment_receipts_admin_table_rows([$this->row(['billing_snapshot' => $json])])[0];
      $this->assertSame('—', $cells[7]);
    }
  }

  /**
   * References and billing names come from residents: every cell is escaped.
   */
  public function testEveryTextCellIsEscaped() {
    $cells = myapi_payment_receipts_admin_table_rows([
      $this->row([
        'status'            => '<i>',
        'condominium_title' => '<b>Sáuco</b>',
        'unit_name'         => '<u>302</u>',
        'reference'         => '<script>x</script>',
        'billing_snapshot'  => json_encode(['first_name' => '<img src=x>', 'last_name' => '', 'document_number' => '']),
      ]),
    ])[0];

    foreach ([2, 4, 5, 6, 7] as $index) {
      $this->assertStringNotContainsString('<', $cells[$index], 'cell ' . $index);
    }
    $this->assertSame('#5012 · &lt;script&gt;x&lt;/script&gt;', $cells[6]);
  }

  /**
   * The number leads to the detail, and it is the only link of the row
   * (decision 7): the payment, the unit and the user are linked from there.
   */
  public function testOnlyTheNumberIsALink() {
    foreach ([$this->row(), $this->row(['id' => 80, 'payment_id' => NULL, 'pdf_fid' => NULL])] as $row) {
      $cells = myapi_payment_receipts_admin_table_rows([$row])[0];

      $this->assertSame('<a href="/admin/content/payment-receipts/' . $row->id . '">000277</a>', $cells[0]);
      foreach (array_slice($cells, 1, NULL, TRUE) as $index => $cell) {
        $this->assertStringNotContainsString('<a ', $cell, 'cell ' . $index);
      }
    }
  }

  /* -------------------------------------------------------------------------
   * The query.
   * ---------------------------------------------------------------------- */

  /**
   * A {myapi_payment_receipts} fixture row. The columns a filter reads through
   * a join are seeded under their QUALIFIED names; the rest under the alias
   * the row helpers read.
   */
  private function receiptRow(array $overrides = []) {
    return $overrides + [
      'id'               => 31,
      'number'           => 277,
      'version'          => 1,
      'status'           => 'generated',
      'created'          => mktime(9, 5, 0, 12, 3, 2026),
      'pdf_fid'          => 900,
      'payment_nid'      => 5012,
      'condominium_nid'  => 12,
      'payer_uid'        => 8,
      'security_code'    => 'ABCDEFGHJKLMNPQRSTUV',
      'billing_snapshot' => drupal_json_encode([
        'first_name'      => 'María',
        'last_name'       => 'Muñoz',
        'document_number' => '0102030405',
        'email'           => 'maria@example.com',
        'address'         => 'Av. Solano 1-23',
        'phone'           => '0991234567',
      ]),
      'condominium_title' => 'Edificio El Sáuco',
      'payment_id'        => 5012,
      'fre.field_referencia_value'      => 'ABC-9',
      'nv.title'                        => 'VIV-0302',
      'fnv.field_nombre_vivienda_value' => 'Torre B 302',
      'u.name'                          => 'apena',
      'u.mail'                          => 'ana.pena@example.com',
      'un.field_nombre_value'           => 'Ana',
      'ua.field_apellidos_value'        => 'Peña',
      'uc.field_cedula_value'           => '0908070605',
    ];
  }

  private function noFilters(array $overrides = []) {
    return $overrides + [
      'payment'     => NULL,
      'number'      => NULL,
      'condominium' => NULL,
      'unit'        => NULL,
      'user'        => NULL,
      'status'      => NULL,
      'date_from'   => NULL,
      'date_to'     => NULL,
    ];
  }

  private function pageIds(array $filters) {
    return array_map('intval', array_column(myapi_payment_receipts_admin_fetch_page($this->noFilters($filters)), 'id'));
  }

  /**
   * The base table is not {node} and both roles see every condominium, so the
   * query carries no node_access tag (decision 15).
   */
  public function testThePageQueryHasThePagerAndNoNodeAccessTag() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    myapi_payment_receipts_admin_fetch_page($this->noFilters());

    $query = myapi_test_db_queries('myapi_payment_receipts')[0];
    $this->assertSame([], $query['tags']);
    $this->assertSame(['PagerDefault'], $query['extenders']);
    $this->assertSame(['start' => 0, 'length' => 20], $query['range']);
  }

  public function testEveryJoinIsLeft() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    myapi_payment_receipts_admin_fetch_page($this->noFilters());

    $types = array_unique(array_column(myapi_test_db_queries('myapi_payment_receipts')[0]['joins'], 'type'));
    $this->assertSame(['LEFT'], array_values($types));
  }

  /**
   * The list never reads the security code.
   */
  public function testTheSecurityCodeIsNotProjected() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    myapi_payment_receipts_admin_fetch_page($this->noFilters());

    $query = myapi_test_db_queries('myapi_payment_receipts')[0];
    $this->assertFalse($query['select_all']);
    $this->assertNotContains('security_code', $query['fields']);
  }

  /**
   * One row per version, the latest first; on a tie, the higher id.
   */
  public function testTheOrderIsCreatedThenIdDescending() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 31, 'created' => mktime(9, 0, 0, 12, 3, 2026), 'status' => 'voided']),
      $this->receiptRow(['id' => 32, 'created' => mktime(9, 0, 0, 12, 1, 2026)]),
      $this->receiptRow(['id' => 33, 'created' => mktime(9, 0, 0, 12, 3, 2026), 'version' => 2]),
    ]]);

    $this->assertSame([33, 31, 32], $this->pageIds([]));
  }

  /**
   * The fetched rows are the ones the table helpers read.
   */
  public function testAFetchedRowFeedsTheTable() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    $cells = myapi_payment_receipts_admin_table_rows(myapi_payment_receipts_admin_fetch_page($this->noFilters()))[0];

    $this->assertSame('<a href="/admin/content/payment-receipts/31">000277</a>', $cells[0]);
    $this->assertSame('Torre B 302', $cells[5]);
    $this->assertSame('#5012 · ABC-9', $cells[6]);
    $this->assertSame('María Muñoz (0102030405)', $cells[7]);
  }

  /**
   * payment=123 is a nid AND a reference; payment=ABC-9 only a reference.
   */
  public function testThePaymentFilterSearchesByNidAndByReference() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 1, 'payment_nid' => 123, 'fre.field_referencia_value' => 'ABC-9']),
      $this->receiptRow(['id' => 2, 'payment_nid' => 456, 'fre.field_referencia_value' => 'TRX-00123-B']),
      $this->receiptRow(['id' => 3, 'payment_nid' => 789, 'fre.field_referencia_value' => NULL]),
    ]]);

    $this->assertSame([2, 1], $this->pageIds(['payment' => '123']));
    $group = myapi_test_db_queries('myapi_payment_receipts')[0]['conditions'][0]['group'];
    $this->assertSame('OR', $group->conjunction());
    $this->assertSame(
      ['fre.field_referencia_value', 'r.payment_nid'],
      array_column($group->conditions(), 'field')
    );

    myapi_test_db_seed($GLOBALS['myapi_test_db']);
    $this->assertSame([1], $this->pageIds(['payment' => 'ABC-9']));
    $group = myapi_test_db_queries('myapi_payment_receipts')[0]['conditions'][0]['group'];
    $this->assertSame(['fre.field_referencia_value'], array_column($group->conditions(), 'field'));
  }

  public function testTheNumberCondominiumAndStatusFiltersAreExact() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 1]),
      $this->receiptRow(['id' => 2, 'number' => 278, 'condominium_nid' => 14, 'status' => 'voided']),
    ]]);

    $this->assertSame([2], $this->pageIds(['number' => 278]));
    $this->assertSame([2], $this->pageIds(['condominium' => 14]));
    $this->assertSame([2], $this->pageIds(['status' => 'voided']));
    $this->assertSame([1], $this->pageIds(['number' => 277, 'condominium' => 12, 'status' => 'generated']));
    $this->assertSame([], $this->pageIds(['number' => 277, 'status' => 'voided']));
  }

  /**
   * The unit is searched in its title and in its name; with a condominium
   * chosen, a unit of the same name elsewhere stays out.
   */
  public function testTheUnitFilterIsBoundedByTheCondominium() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 1]),
      $this->receiptRow(['id' => 2, 'condominium_nid' => 14]),
      $this->receiptRow(['id' => 3, 'nv.title' => 'VIV-0101', 'fnv.field_nombre_vivienda_value' => 'Torre A 101']),
    ]]);

    $this->assertSame([2, 1], $this->pageIds(['unit' => '302']));
    $this->assertSame([3], $this->pageIds(['unit' => 'VIV-0101']));
    $this->assertSame([1], $this->pageIds(['unit' => '302', 'condominium' => 12]));
  }

  /**
   * The user filter is an OR of the snapshot and the payer's account
   * (decision 10).
   */
  public function testTheUserFilterSearchesTheSnapshotAndThePayerAccount() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      // Billed to María Muñoz, paid by the account of Ana Peña.
      $this->receiptRow(['id' => 1]),
      // A back-office payment whose holder has no account.
      $this->receiptRow([
        'id'               => 2,
        'payer_uid'        => NULL,
        'billing_snapshot' => drupal_json_encode(['first_name' => 'José', 'last_name' => 'Ordóñez', 'document_number' => '1717171717', 'email' => '', 'address' => '', 'phone' => '']),
        'u.name' => NULL, 'u.mail' => NULL, 'un.field_nombre_value' => NULL, 'ua.field_apellidos_value' => NULL, 'uc.field_cedula_value' => NULL,
      ]),
    ]]);

    $this->assertSame([1], $this->pageIds(['user' => 'Muñoz']), 'the snapshot, with its accent');
    $this->assertSame([2], $this->pageIds(['user' => 'Ordóñez']), 'a holder with no account');
    $this->assertSame([1], $this->pageIds(['user' => 'ana.pena@example.com']), 'the account mail');
    $this->assertSame([1], $this->pageIds(['user' => '0908070605']), 'the profile document');
    $this->assertSame([2], $this->pageIds(['user' => '1717171717']), 'the snapshot document');
    $this->assertSame([], $this->pageIds(['user' => 'Zambrano']));

    $group = myapi_test_db_queries('myapi_payment_receipts')[0]['conditions'][0]['group'];
    $this->assertSame('OR', $group->conjunction());
    $this->assertSame(
      ['r.billing_snapshot', 'u.name', 'u.mail', 'un.field_nombre_value', 'ua.field_apellidos_value', 'uc.field_cedula_value'],
      array_column($group->conditions(), 'field')
    );
    $this->assertSame('REGEXP', $group->conditions()[0]['operator']);
  }

  /**
   * The snapshot is JSON: its six keys, its punctuation and the \uXXXX
   * escapes of its accents are in every row. A search for 'name', 'email' or
   * 'u00' must not return the whole list — and with it the whole CSV.
   */
  public function testTheUserFilterDoesNotMatchTheJsonAroundTheValues() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 1]),
      $this->receiptRow(['id' => 2, 'billing_snapshot' => drupal_json_encode(['first_name' => 'José', 'last_name' => 'Ordóñez', 'document_number' => '1717171717', 'email' => 'jose@correo.ec', 'address' => 'Calle Larga 4-12', 'phone' => '072888000'])]),
    ]]);

    foreach (['name', 'first_name', 'email', 'phone', 'address', 'men', 'u00', '00f', '":"'] as $text) {
      $this->assertSame([], $this->pageIds(['user' => $text]), $text);
    }

    // The values are still searched, whole or in part, in any of the six.
    $this->assertSame([2], $this->pageIds(['user' => 'Larga']));
    $this->assertSame([2], $this->pageIds(['user' => '888000']));
    $this->assertSame([1], $this->pageIds(['user' => 'maria@example']));
    // Row 1 holds 'Mar\u00eda Mu\u00f1oz' and no '00' in any value.
    $this->assertSame([2], $this->pageIds(['user' => '00']), 'the phone of row 2, not the escapes of row 1');
  }

  /**
   * A filter that reaches the query with text that cannot be encoded searches
   * the payer's account only: it does not turn into "every snapshot".
   */
  public function testAnUnencodableUserFilterDoesNotMatchEverySnapshot() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    $this->assertSame([], $this->pageIds(['user' => "\xFF"]));

    $group = myapi_test_db_queries('myapi_payment_receipts')[0]['conditions'][0]['group'];
    $this->assertNotContains('r.billing_snapshot', array_column($group->conditions(), 'field'));
  }

  /**
   * Each bound covers its whole day and works alone.
   */
  public function testTheDateRangeCoversWholeDays() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 1, 'created' => mktime(0, 0, 0, 12, 1, 2026)]),
      $this->receiptRow(['id' => 2, 'created' => mktime(23, 59, 59, 12, 2, 2026)]),
      $this->receiptRow(['id' => 3, 'created' => mktime(0, 0, 0, 12, 3, 2026)]),
    ]]);

    $this->assertSame([2, 1], $this->pageIds(['date_from' => '2026-12-01', 'date_to' => '2026-12-02']));
    $this->assertSame([3, 2], $this->pageIds(['date_from' => '2026-12-02']));
    $this->assertSame([1], $this->pageIds(['date_to' => '2026-12-01']));
  }

  /* -------------------------------------------------------------------------
   * The detail: its blocks.
   * ---------------------------------------------------------------------- */

  /**
   * A full {myapi_payment_receipts} row, as myapi_payment_receipt_load()
   * answers it.
   */
  private function receipt(array $overrides = []) {
    return (object) $this->receiptRow($overrides);
  }

  /**
   * The cells of a label/value block, as plain [label, value] pairs.
   */
  private function pairs(array $rows) {
    $pairs = [];
    foreach ($rows as $row) {
      $this->assertTrue($row[0]['header']);
      $pairs[$row[0]['data']] = $row[1];
    }

    return $pairs;
  }

  public function testTheReceiptBlockCarriesItsSixValues() {
    $this->assertSame([
      'Número'              => '000277',
      'Versión'             => '1',
      'Estado'              => 'Generado',
      'Código de seguridad' => 'ABCDEFGHJKLMNPQRSTUV',
      'Fecha de emisión'    => '03/12/2026 09:05',
      'Condominio'          => 'Edificio El Sáuco',
    ], $this->pairs(myapi_payment_receipts_admin_detail_receipt_rows($this->receipt(), 'Edificio El Sáuco')));

    $pairs = $this->pairs(myapi_payment_receipts_admin_detail_receipt_rows($this->receipt(['status' => 'voided']), NULL));
    $this->assertSame('Anulado', $pairs['Estado']);
    $this->assertSame('—', $pairs['Condominio']);
  }

  public function testTheReceiptBlockSaysWhenThePaymentWasDeleted() {
    $rows = myapi_payment_receipts_admin_detail_receipt_rows($this->receipt(['status' => 'voided', 'void_reason' => 'payment_deleted']), NULL);
    $this->assertSame('Pago borrado', $this->pairs($rows)['Motivo de anulación']);

    $rows = myapi_payment_receipts_admin_detail_receipt_rows($this->receipt(['status' => 'voided', 'void_reason' => NULL]), NULL);
    $this->assertArrayNotHasKey('Motivo de anulación', $this->pairs($rows));
  }

  public function testTheBillingBlockCarriesTheSixSnapshotValues() {
    $this->assertSame([
      'Nombres'      => 'María',
      'Apellidos'    => 'Muñoz',
      'Cédula o RUC' => '0102030405',
      'Correo'       => 'maria@example.com',
      'Dirección'    => 'Av. Solano 1-23',
      'Teléfono'     => '0991234567',
    ], $this->pairs(myapi_payment_receipts_admin_detail_billing_rows($this->receipt()->billing_snapshot)));
  }

  /**
   * The snapshot is what a resident or an operator typed: every value is
   * escaped, and an empty one is a dash.
   */
  public function testAScriptInTheSnapshotIsEscaped() {
    $json = drupal_json_encode(['first_name' => '<script>alert(1)</script>', 'last_name' => 'O\'Brien & Co', 'address' => '']);

    $pairs = $this->pairs(myapi_payment_receipts_admin_detail_billing_rows($json));

    $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $pairs['Nombres']);
    $this->assertSame('O&#039;Brien &amp; Co', $pairs['Apellidos']);
    $this->assertSame('—', $pairs['Dirección']);

    $build = myapi_payment_receipts_admin_detail_build($this->detail(['receipt' => $this->receipt(['billing_snapshot' => $json])]));
    $this->assertStringNotContainsString('<script>', $this->flatten($build));
  }

  public function testABrokenSnapshotHasNoBillingRows() {
    $this->assertNull(myapi_payment_receipts_admin_detail_billing_rows('{broken'));

    $build = myapi_payment_receipts_admin_detail_build($this->detail(['receipt' => $this->receipt(['billing_snapshot' => '{broken'])]));
    $this->assertStringContainsString('Datos no disponibles', $build['billing']['#markup']);
  }

  public function testThePdfBlockLinksToTheFile() {
    $markup = myapi_payment_receipts_admin_detail_pdf_markup('http://example.test/system/files/payment_receipts/12/000277.pdf');

    $this->assertStringContainsString('href="http://example.test/system/files/payment_receipts/12/000277.pdf"', $markup);
  }

  /**
   * A 'pending' or 'failed' receipt, or a just-voided one whose watermarked
   * PDF is still in the queue: no link at all.
   */
  public function testWithoutAPdfTheBlockSaysSoAndLinksNowhere() {
    $this->assertSame('PDF no disponible', myapi_payment_receipts_admin_detail_pdf_markup(NULL));

    $build = myapi_payment_receipts_admin_detail_build($this->detail(['pdf_url' => NULL]));
    $flat = $this->flatten($build);
    $this->assertStringContainsString('PDF no disponible', $flat);
    $this->assertStringNotContainsString('system/files/', $flat);
  }

  public function testThePaymentLinkIsTheEditFormOnlyForWhoMayEdit() {
    $receipt = $this->receipt();

    $this->assertSame(
      '<a href="/node/5012/edit">#5012</a>',
      myapi_payment_receipts_admin_detail_payment_markup($receipt, ['nid' => 5012, 'can_edit' => TRUE])
    );
    $this->assertSame(
      '<a href="/node/5012">#5012</a>',
      myapi_payment_receipts_admin_detail_payment_markup($receipt, ['nid' => 5012, 'can_edit' => FALSE])
    );
    $this->assertSame('Pago eliminado (#5012)', myapi_payment_receipts_admin_detail_payment_markup($receipt, NULL));
  }

  public function testTheUnitLinkFollowsTheSameRule() {
    $this->assertSame(
      '<a href="/node/77/edit">Torre B 302</a>',
      myapi_payment_receipts_admin_detail_unit_markup(['nid' => 77, 'name' => 'Torre B 302', 'can_edit' => TRUE])
    );
    $this->assertSame(
      '<a href="/node/77">&lt;b&gt;302&lt;/b&gt;</a>',
      myapi_payment_receipts_admin_detail_unit_markup(['nid' => 77, 'name' => '<b>302</b>', 'can_edit' => FALSE])
    );
    $this->assertSame('—', myapi_payment_receipts_admin_detail_unit_markup(NULL));
  }

  public function testTheUserHasThreeShapes() {
    $this->assertSame('<a href="/user/8">Ana Peña</a>', myapi_payment_receipts_admin_detail_user_markup(['uid' => 8, 'name' => 'Ana Peña']));
    $this->assertSame('Usuario eliminado (#8)', myapi_payment_receipts_admin_detail_user_markup(['uid' => 8, 'name' => NULL]));
    $this->assertSame('Sin usuario', myapi_payment_receipts_admin_detail_user_markup(NULL));
  }

  public function testTheOtherVersionsLinkToTheirOwnDetail() {
    $rows = myapi_payment_receipts_admin_detail_version_rows([
      (object) ['id' => 30, 'version' => 1, 'status' => 'voided', 'created' => mktime(8, 0, 0, 12, 1, 2026), 'pdf_fid' => NULL],
    ]);

    $this->assertSame([[
      '<a href="/admin/content/payment-receipts/30">1</a>',
      'Anulado',
      '01/12/2026 08:00',
      'No',
    ]], $rows);
  }

  /**
   * What myapi_payment_receipts_admin_detail_load() answers for a receipt with
   * everything in place.
   */
  private function detail(array $overrides = []) {
    return $overrides + [
      'receipt'           => $this->receipt(),
      'condominium_title' => 'Edificio El Sáuco',
      'pdf_url'           => 'http://example.test/system/files/payment_receipts/12/000277.pdf',
      'payment'           => ['nid' => 5012, 'can_edit' => TRUE],
      'unit'              => ['nid' => 77, 'name' => 'Torre B 302', 'can_edit' => TRUE],
      'payer'             => ['uid' => 8, 'name' => 'Ana Peña'],
      'versions'          => [],
    ];
  }

  /**
   * Every piece of markup of a render array, concatenated.
   */
  private function flatten(array $build) {
    $text = '';
    array_walk_recursive($build, function ($value) use (&$text) {
      if (is_string($value)) {
        $text .= $value . "\n";
      }
    });

    return $text;
  }

  public function testTheDetailHasItsBlocksInOrder() {
    $build = myapi_payment_receipts_admin_detail_build($this->detail());

    $this->assertSame(['back', 'receipt', 'pdf', 'mail', 'billing', 'related'], array_keys($build));
    $this->assertSame(
      ['Pago' => '<a href="/node/5012/edit">#5012</a>', 'Vivienda' => '<a href="/node/77/edit">Torre B 302</a>', 'Usuario' => '<a href="/user/8">Ana Peña</a>'],
      $this->pairs($build['related']['#rows'])
    );
    $this->assertStringContainsString('system/files/payment_receipts/12/000277.pdf', $build['pdf']['#markup']);
  }

  /**
   * With one version the block does not exist; with two, the detail of the v2
   * lists the v1.
   */
  public function testTheOtherVersionsBlockExistsOnlyWhenThereAreOtherVersions() {
    $this->assertArrayNotHasKey('versions', myapi_payment_receipts_admin_detail_build($this->detail()));

    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt'  => $this->receipt(['id' => 32, 'version' => 2]),
      'versions' => [(object) ['id' => 31, 'version' => 1, 'status' => 'voided', 'created' => mktime(8, 0, 0, 12, 1, 2026), 'pdf_fid' => 899]],
    ]));

    $this->assertSame(['Versión', 'Estado', 'Emitido', 'PDF'], $build['versions']['#header']);
    $this->assertSame('<a href="/admin/content/payment-receipts/31">1</a>', $build['versions']['#rows'][0][0]);
    $this->assertSame('Anulado', $build['versions']['#rows'][0][1]);
  }

  /* -------------------------------------------------------------------------
   * The detail: the last error and the retry button (SPEC 149).
   * ---------------------------------------------------------------------- */

  const ERROR_PHRASE = 'No se pudo generar el PDF. Puede reintentarlo con el botón de abajo; si vuelve a fallar, avise a soporte con este detalle.';
  const ERROR_PHRASE_WITHOUT_BUTTON = 'No se pudo generar el PDF. Avise a soporte con este detalle.';

  private function failedReceipt(array $overrides = []) {
    return $this->receipt($overrides + [
      'status'          => 'failed',
      'pdf_fid'         => NULL,
      'last_error'      => 'TCPDF library not found.',
      'last_error_time' => mktime(14, 7, 0, 12, 1, 2026),
    ]);
  }

  public function testWithoutALastErrorThereIsNoErrorBlock() {
    $this->assertNull(myapi_payment_receipts_admin_detail_error_markup($this->receipt(), TRUE));
    $this->assertNull(myapi_payment_receipts_admin_detail_error_markup($this->receipt(['last_error' => NULL, 'last_error_time' => NULL]), TRUE));
    $this->assertNull(myapi_payment_receipts_admin_detail_error_markup($this->receipt(), FALSE));
    $this->assertArrayNotHasKey('last_error', myapi_payment_receipts_admin_detail_build($this->detail()));
  }

  public function testTheErrorBlockCarriesTheDateThePhraseAndTheReason() {
    $markup = myapi_payment_receipts_admin_detail_error_markup($this->failedReceipt(), TRUE);

    $this->assertSame(
      '<p>01/12/2026 14:07</p><p>' . self::ERROR_PHRASE . '</p><pre>TCPDF library not found.</pre>',
      $markup
    );
  }

  /**
   * Without the button the sentence does not promise one: same date, same
   * reason, and the operator is sent to support.
   */
  public function testWithoutTheButtonTheErrorBlockDoesNotMentionIt() {
    $markup = myapi_payment_receipts_admin_detail_error_markup($this->failedReceipt(), FALSE);

    $this->assertSame(
      '<p>01/12/2026 14:07</p><p>' . self::ERROR_PHRASE_WITHOUT_BUTTON . '</p><pre>TCPDF library not found.</pre>',
      $markup
    );
    $this->assertStringNotContainsString('botón', $markup);
  }

  public function testAScriptInTheLastErrorIsEscaped() {
    $markup = myapi_payment_receipts_admin_detail_error_markup($this->failedReceipt([
      'last_error' => '<script>alert(1)</script> & "quotes"',
    ]), TRUE);

    $this->assertStringNotContainsString('<script>', $markup);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quotes&quot;', $markup);

    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt' => $this->failedReceipt(['last_error' => '<script>alert(1)</script>']),
    ]));
    $this->assertStringNotContainsString('<script>', $this->flatten($build));
  }

  public function testTheErrorBlockSitsRightUnderTheReceiptBlock() {
    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt'   => $this->failedReceipt(),
      'pdf_url'   => NULL,
      'can_retry' => TRUE,
    ]));

    $this->assertSame(['back', 'receipt', 'last_error', 'retry', 'pdf', 'mail', 'billing', 'related'], array_keys($build));
    $this->assertStringStartsWith('<h2>Último error</h2>', $build['last_error']['#markup']);
    $this->assertStringContainsString(self::ERROR_PHRASE, $build['last_error']['#markup']);
    $this->assertSame('<p><a href="/admin/content/payment-receipts/31/retry">Reintentar</a></p>', $build['retry']['#markup']);
  }

  public function testTheButtonFollowsCanRetryAndNotTheError() {
    // A pending receipt whose queue item was lost: no error, and a button.
    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt'   => $this->receipt(['status' => 'pending', 'pdf_fid' => NULL]),
      'pdf_url'   => NULL,
      'can_retry' => TRUE,
    ]));
    $this->assertSame(['back', 'receipt', 'retry', 'pdf', 'mail', 'billing', 'related'], array_keys($build));

    // An earlier version that failed: its error, and no button.
    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt'   => $this->failedReceipt(),
      'can_retry' => FALSE,
    ]));
    $this->assertArrayHasKey('last_error', $build);
    $this->assertArrayNotHasKey('retry', $build);
    $this->assertStringNotContainsString('/retry', $this->flatten($build));
    $this->assertStringContainsString(self::ERROR_PHRASE_WITHOUT_BUTTON, $build['last_error']['#markup']);
    $this->assertStringNotContainsString('botón', $build['last_error']['#markup'], 'no button, no promise of one');
  }

  /**
   * @dataProvider canRetryCases
   */
  public function testTheDetailOffersTheRetryOnlyWithTheThreeConditions($expected, array $receipt) {
    $this->seedDetail([$this->receiptRow($receipt)]);

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertSame($expected, $detail['can_retry']);
    $this->assertSame($expected, array_key_exists('retry', myapi_payment_receipts_admin_detail_build($detail)));
  }

  public static function canRetryCases() {
    return [
      'failed without PDF'  => [TRUE, ['status' => 'failed', 'pdf_fid' => NULL]],
      'pending without PDF' => [TRUE, ['status' => 'pending', 'pdf_fid' => NULL]],
      'voided without PDF'  => [TRUE, ['status' => 'voided', 'pdf_fid' => NULL]],
      'generated'           => [FALSE, ['status' => 'generated']],
      'superseded'          => [FALSE, ['status' => 'superseded', 'pdf_fid' => NULL]],
      'voided with PDF'     => [FALSE, ['status' => 'voided']],
    ];
  }

  public function testAnEarlierVersionIsNeverOfferedTheRetry() {
    $this->seedDetail([
      $this->receiptRow(['status' => 'voided', 'pdf_fid' => NULL]),
      $this->receiptRow(['id' => 32, 'version' => 2, 'status' => 'failed', 'pdf_fid' => NULL, 'security_code' => 'BBBBBBBBBBBBBBBBBBBB']),
    ]);

    $this->assertFalse(myapi_payment_receipts_admin_detail_load(31)['can_retry']);
    $this->assertTrue(myapi_payment_receipts_admin_detail_load(32)['can_retry']);
  }

  /* -------------------------------------------------------------------------
   * The retry route, its form and its messages (SPEC 149).
   * ---------------------------------------------------------------------- */

  public function testTheRetryRouteIsA404ForWhatMayNotBeRetried() {
    $this->seedDetail([$this->receiptRow()]);

    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('31'), 'a generated receipt');
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('999'), 'no such receipt');
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('abc'));
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('0'));
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('csv'));
  }

  public function testTheRetryRouteIsA404ForAnEarlierVersion() {
    $this->seedDetail([
      $this->receiptRow(['status' => 'failed', 'pdf_fid' => NULL]),
      $this->receiptRow(['id' => 32, 'version' => 2, 'status' => 'generated', 'security_code' => 'BBBBBBBBBBBBBBBBBBBB']),
    ]);

    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_retry_page('31'));
  }

  public function testTheRetryRouteAnswersTheConfirmationWithTheReceiptNumber() {
    $this->seedDetail([$this->receiptRow(['status' => 'failed', 'pdf_fid' => NULL])]);

    $form = myapi_payment_receipts_admin_retry_page('31');

    $this->assertSame('myapi_payment_receipts_admin_retry_form', $form['#form_id']);
    $this->assertSame(['#type' => 'value', '#value' => 31], $form['receipt_id']);
    $this->assertSame('¿Reintentar el comprobante 000277?', $form['#myapi_test_confirm']['question']);
    $this->assertSame('admin/content/payment-receipts/31', $form['#myapi_test_confirm']['path'], 'cancel goes back to the detail');
    $this->assertSame('Reintentar', $form['#myapi_test_confirm']['yes']);
    $this->assertSame('Cancelar', $form['#myapi_test_confirm']['no']);
  }

  public function testTheRetryRouteHasTheAccessOfTheListing() {
    $items = myapi_menu();

    $retry = $items['admin/content/payment-receipts/%/retry'];
    $this->assertSame('myapi_payments_admin_access', $retry['access callback']);
    $this->assertSame($items['admin/content/payment-receipts']['access callback'], $retry['access callback']);
    $this->assertSame('myapi_payment_receipts_admin_retry_page', $retry['page callback']);
    $this->assertSame([3], $retry['page arguments']);
    $this->assertSame(MENU_CALLBACK, $retry['type']);
  }

  /**
   * @dataProvider retryMessages
   */
  public function testEachRetryResultHasItsMessage(array $outcome, $text, $type) {
    $this->assertSame(['text' => $text, 'type' => $type], myapi_payment_receipts_admin_retry_message($outcome));
  }

  public static function retryMessages() {
    return [
      'generated' => [['result' => 'generated', 'error' => NULL], 'Comprobante generado. El correo al pagador sale en un minuto.', 'status'],
      'voided'    => [['result' => 'voided_generated', 'error' => NULL], 'PDF del comprobante anulado generado.', 'status'],
      'failed'    => [['result' => 'failed', 'error' => 'TCPDF library not found.'], 'No se pudo generar el comprobante: TCPDF library not found.', 'error'],
      'locked'    => [['result' => 'locked', 'error' => NULL], 'El comprobante se está generando en este momento. Vuelva a abrirlo en un minuto.', 'warning'],
      'unneeded'  => [['result' => 'not_needed', 'error' => NULL], 'El comprobante ya no necesita reintento.', 'warning'],
      'escaped'   => [['result' => 'failed', 'error' => '<script>x</script>'], 'No se pudo generar el comprobante: &lt;script&gt;x&lt;/script&gt;', 'error'],
      'no reason' => [['result' => 'failed', 'error' => NULL], 'No se pudo generar el comprobante:', 'error'],
    ];
  }

  /**
   * The submit handler end to end, on the two results that need no PDF: it
   * runs the retry, says what happened and always lands on the detail.
   */
  public function testTheSubmitTellsTheResultAndGoesBackToTheDetail() {
    $this->seedDetail([$this->receiptRow()]);
    $form_state = ['values' => ['receipt_id' => 31]];

    myapi_payment_receipts_admin_retry_form_submit([], $form_state);

    $this->assertSame('admin/content/payment-receipts/31', $form_state['redirect']);
    $this->assertSame([['message' => 'El comprobante ya no necesita reintento.', 'type' => 'warning']], $GLOBALS['myapi_test_messages']);
  }

  public function testTheSubmitOfALockedReceiptSaysSo() {
    $this->seedDetail([$this->receiptRow(['status' => 'failed', 'pdf_fid' => NULL])]);
    $GLOBALS['myapi_test_locks_taken'] = ['myapi_payment_receipt_31'];
    $form_state = ['values' => ['receipt_id' => 31]];

    myapi_payment_receipts_admin_retry_form_submit([], $form_state);

    $this->assertSame('admin/content/payment-receipts/31', $form_state['redirect']);
    $this->assertSame('warning', $GLOBALS['myapi_test_messages'][0]['type']);
    $this->assertStringContainsString('se está generando', $GLOBALS['myapi_test_messages'][0]['message']);
  }

  /* -------------------------------------------------------------------------
   * The detail: the "Correo" block (SPEC 150).
   * ---------------------------------------------------------------------- */

  const PDF_URI = 'private://payment_receipts/12/000277.pdf';

  /**
   * The five keys are spelled out, like the receipt statuses above.
   */
  public function testTheFiveMailStatusesHaveALabel() {
    $this->assertSame([
      'queued'    => 'En cola',
      'sent'      => 'Enviado',
      'failed'    => 'No enviado',
      'skipped'   => 'Sin dirección válida',
      'cancelled' => 'Cancelado',
    ], myapi_payment_receipts_admin_mail_status_options());
    $this->assertSame('bounced', myapi_payment_receipts_admin_mail_status_label('bounced'), 'an unknown value prints raw');
    // The catalogue is keyed by the stored values, wherever they are defined.
    $this->assertSame(
      [MYAPI_PAYMENT_RECEIPT_MAIL_QUEUED, MYAPI_PAYMENT_RECEIPT_MAIL_SENT, MYAPI_PAYMENT_RECEIPT_MAIL_FAILED, MYAPI_PAYMENT_RECEIPT_MAIL_SKIPPED, MYAPI_PAYMENT_RECEIPT_MAIL_CANCELLED],
      array_keys(myapi_payment_receipts_admin_mail_status_options())
    );
  }

  public function testTheMailBlockCarriesTheRecipientTheStatusAndTheDate() {
    $rows = myapi_payment_receipts_admin_detail_mail_rows($this->receipt([
      'mail_to'     => 'maria@example.com',
      'mail_status' => 'queued',
      'mail_time'   => mktime(14, 7, 0, 12, 1, 2026),
    ]));

    $this->assertSame(
      ['Destinatario' => 'maria@example.com', 'Estado' => 'En cola', 'Fecha' => '01/12/2026 14:07'],
      $this->pairs($rows)
    );
  }

  /**
   * "Enviado" is what the mail server said, and the block says so.
   */
  public function testASentMailSaysWhatSentMeans() {
    $pairs = $this->pairs(myapi_payment_receipts_admin_detail_mail_rows($this->receipt([
      'mail_to' => 'maria@example.com', 'mail_status' => 'sent', 'mail_time' => 1,
    ])));

    $this->assertStringStartsWith('Enviado', $pairs['Estado']);
    $this->assertStringContainsString('No confirma que haya llegado a la bandeja.', $pairs['Estado']);

    foreach (['queued', 'failed', 'skipped', 'cancelled'] as $status) {
      $pairs = $this->pairs(myapi_payment_receipts_admin_detail_mail_rows($this->receipt(['mail_status' => $status])));
      $this->assertStringNotContainsString('bandeja', $pairs['Estado'], $status);
    }
  }

  public function testASkippedMailWithoutAddressShowsADash() {
    $pairs = $this->pairs(myapi_payment_receipts_admin_detail_mail_rows($this->receipt([
      'mail_to' => NULL, 'mail_status' => 'skipped', 'mail_time' => NULL,
    ])));

    $this->assertSame(['Destinatario' => '—', 'Estado' => 'Sin dirección válida', 'Fecha' => '—'], $pairs);
  }

  /**
   * A skipped send stores the invalid text that was tried, as it came.
   */
  public function testAScriptInTheMailAddressIsEscaped() {
    $pairs = $this->pairs(myapi_payment_receipts_admin_detail_mail_rows($this->receipt([
      'mail_to' => '<script>x</script>', 'mail_status' => 'skipped', 'mail_time' => 1,
    ])));

    $this->assertSame('&lt;script&gt;x&lt;/script&gt;', $pairs['Destinatario']);
  }

  /**
   * A receipt from before the 7057 has no such columns at all.
   */
  public function testWithoutAMailStatusTheBlockIsOneLine() {
    $this->assertNull(myapi_payment_receipts_admin_detail_mail_rows($this->receipt()));
    $this->assertNull(myapi_payment_receipts_admin_detail_mail_rows($this->receipt(['mail_to' => 'x@example.com', 'mail_status' => NULL])));

    $build = myapi_payment_receipts_admin_detail_build($this->detail());

    $this->assertSame('<h2>Correo</h2><p>Sin registro de envío</p>', $build['mail']['#markup']);
  }

  public function testTheMailBlockSitsUnderThePdfAndTheButtonUnderIt() {
    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt'    => $this->receipt(['mail_to' => 'maria@example.com', 'mail_status' => 'sent', 'mail_time' => 1]),
      'can_resend' => TRUE,
    ]));

    $this->assertSame(['back', 'receipt', 'pdf', 'mail', 'resend', 'billing', 'related'], array_keys($build));
    $this->assertSame('<h2>Correo</h2>', $build['mail']['#prefix']);
    $this->assertSame('<p><a href="/admin/content/payment-receipts/31/resend">Reenviar correo</a></p>', $build['resend']['#markup']);
  }

  public function testWithoutCanResendThereIsNoButton() {
    $build = myapi_payment_receipts_admin_detail_build($this->detail([
      'receipt' => $this->receipt(['mail_to' => 'maria@example.com', 'mail_status' => 'sent', 'mail_time' => 1]),
    ]));

    $this->assertArrayNotHasKey('resend', $build);
    $this->assertStringNotContainsString('/resend', $this->flatten($build));
  }

  /* -------------------------------------------------------------------------
   * The resend: when it is offered, its route, its form (SPEC 150).
   * ---------------------------------------------------------------------- */

  /**
   * Puts the PDF of the seeded receipt on disk.
   */
  private function storePdf() {
    $path = tempnam(sys_get_temp_dir(), 'myapi-receipt-');
    file_put_contents($path, '%PDF-1.7 test');
    $this->tempFiles[] = $path;
    $GLOBALS['myapi_test_realpath_map'][self::PDF_URI] = $path;
  }

  private function mailQueue() {
    return array_column(myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'data');
  }

  private function storedReceipt($id = 31) {
    return myapi_payment_receipt_load($id);
  }

  /**
   * @dataProvider canResendCases
   */
  public function testTheDetailOffersTheResendOnlyForAGeneratedReceiptWithItsFile($expected, array $receipt, $file_on_disk = TRUE) {
    $this->seedDetail([$this->receiptRow($receipt)]);
    if ($file_on_disk) {
      $this->storePdf();
    }

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertSame($expected, $detail['can_resend']);
    $this->assertSame($expected, array_key_exists('resend', myapi_payment_receipts_admin_detail_build($detail)));
    $this->assertSame($expected, is_array(myapi_payment_receipts_admin_resend_page('31')), 'the route follows the button');
  }

  public static function canResendCases() {
    return [
      'generated with its file'          => [TRUE, []],
      'generated, never mailed'          => [TRUE, ['mail_status' => NULL]],
      'generated, mail failed'           => [TRUE, ['mail_to' => 'x@example.com', 'mail_status' => 'failed', 'mail_time' => 1]],
      'generated, file not on disk'      => [FALSE, [], FALSE],
      'generated, managed file gone'     => [FALSE, ['pdf_fid' => 901]],
      'generated without pdf_fid'        => [FALSE, ['pdf_fid' => NULL]],
      'pending'                          => [FALSE, ['status' => 'pending', 'pdf_fid' => NULL]],
      'failed'                           => [FALSE, ['status' => 'failed', 'pdf_fid' => NULL]],
      'voided with its watermarked PDF'  => [FALSE, ['status' => 'voided']],
      'voided without PDF'               => [FALSE, ['status' => 'voided', 'pdf_fid' => NULL]],
      'superseded'                       => [FALSE, ['status' => 'superseded']],
    ];
  }

  /**
   * The path of the PDF is one question with one answer, asked by the button
   * and by the mail formatter alike.
   */
  public function testThePdfPathIsNullUnlessTheFileIsThereAndReadable() {
    $this->seedDetail([$this->receiptRow()]);

    $this->assertNull(myapi_payment_receipt_pdf_path(NULL));
    $this->assertNull(myapi_payment_receipt_pdf_path(0));
    $this->assertNull(myapi_payment_receipt_pdf_path(901), 'no managed file');
    $this->assertNull(myapi_payment_receipt_pdf_path(900), 'a managed file whose file is not on disk');

    $GLOBALS['myapi_test_realpath_map'][self::PDF_URI] = sys_get_temp_dir();
    $this->assertNull(myapi_payment_receipt_pdf_path(900), 'a directory is not a PDF');

    $this->storePdf();
    $this->assertSame($this->tempFiles[0], myapi_payment_receipt_pdf_path(900));
    $this->assertSame('%PDF-1.7 test', myapi_mail_payment_receipt_pdf(900), 'the formatter reads that same file');
  }

  /**
   * A PDF THAT CANNOT BE READ HAS NO BUTTON: the formatter would refuse to
   * attach it and the mail would end 'failed' after three attempts.
   */
  public function testAnUnreadablePdfIsNotOfferedTheResend() {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();
    chmod($this->tempFiles[0], 0000);
    clearstatcache();
    if (is_readable($this->tempFiles[0])) {
      $this->markTestSkipped('This user reads any file (root): an unreadable file cannot be simulated.');
    }

    $this->assertNull(myapi_payment_receipt_pdf_path(900));
    $this->assertNull(myapi_mail_payment_receipt_pdf(900));
    $this->assertFalse(myapi_payment_receipts_admin_detail_load(31)['can_resend']);
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_resend_page('31'));
  }

  public function testAnEarlierVersionIsNeverOfferedTheResend() {
    $this->seedDetail([
      $this->receiptRow(),
      $this->receiptRow(['id' => 32, 'version' => 2, 'status' => 'pending', 'pdf_fid' => NULL, 'security_code' => 'BBBBBBBBBBBBBBBBBBBB']),
    ]);
    $this->storePdf();

    $this->assertFalse(myapi_payment_receipts_admin_detail_load(31)['can_resend'], 'generated, but not the current version');
    $this->assertFalse(myapi_payment_receipts_admin_detail_load(32)['can_resend']);
    $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_resend_page('31'));
  }

  public function testTheResendRouteIsA404ForAnIdThatNamesNoReceipt() {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();

    foreach (['999', 'abc', '0', '-31', 'csv', ''] as $argument) {
      $this->assertSame(MENU_NOT_FOUND, myapi_payment_receipts_admin_resend_page($argument), json_encode($argument));
    }
  }

  public function testTheResendRouteHasTheAccessOfTheListing() {
    $items = myapi_menu();

    $resend = $items['admin/content/payment-receipts/%/resend'];
    $this->assertSame('myapi_payments_admin_access', $resend['access callback']);
    $this->assertSame($items['admin/content/payment-receipts']['access callback'], $resend['access callback']);
    $this->assertSame('myapi_payment_receipts_admin_resend_page', $resend['page callback']);
    $this->assertSame([3], $resend['page arguments']);
    $this->assertSame(MENU_CALLBACK, $resend['type']);
    $this->assertSame('includes/myapi.payment_receipts_admin.inc', $resend['file']);
  }

  public function testTheFormStartsWithTheAddressOfTheLastSend() {
    $this->seedDetail([$this->receiptRow(['mail_to' => 'last@example.com', 'mail_status' => 'sent', 'mail_time' => 1])]);
    $this->storePdf();

    $form = myapi_payment_receipts_admin_resend_page('31');

    $this->assertSame('myapi_payment_receipts_admin_resend_form', $form['#form_id']);
    $this->assertSame(['#type' => 'value', '#value' => 31], $form['receipt_id']);
    $this->assertSame('textfield', $form['mail']['#type']);
    $this->assertSame('Correo', $form['mail']['#title']);
    $this->assertTrue($form['mail']['#required']);
    $this->assertSame(254, $form['mail']['#maxlength']);
    $this->assertSame('last@example.com', $form['mail']['#default_value']);
    $this->assertSame('Reenviar correo', $form['actions']['submit']['#value']);
    $this->assertSame('<a href="/admin/content/payment-receipts/31">Cancelar</a>', $form['actions']['cancel']['#markup']);
    $this->assertStringContainsString('000277', $form['receipt']['#markup']);
  }

  /**
   * A receipt from before the 7057: the snapshot's e-mail.
   */
  public function testWithoutALastSendTheFormStartsWithTheSnapshotAddress() {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();

    $this->assertSame('maria@example.com', myapi_payment_receipts_admin_resend_page('31')['mail']['#default_value']);
  }

  public function testWithNeitherTheFormStartsEmpty() {
    $this->assertSame('', myapi_payment_receipt_resend_default_to($this->receipt(['billing_snapshot' => '{roto'])));
    $this->assertSame('', myapi_payment_receipt_resend_default_to($this->receipt(['billing_snapshot' => '{"email":["x"]}'])));
    $this->assertSame('', myapi_payment_receipt_resend_default_to($this->receipt(['mail_to' => '  ', 'billing_snapshot' => '{}'])));
  }

  /**
   * @dataProvider invalidAddresses
   */
  public function testAnInvalidAddressIsRejectedByTheFormAndEnqueuesNothing($address) {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();
    $form_state = ['values' => ['receipt_id' => 31, 'mail' => $address]];

    myapi_payment_receipts_admin_resend_form_validate([], $form_state);

    $this->assertSame(['mail' => 'El correo no es válido.'], $GLOBALS['myapi_test_form_errors']);
    $this->assertSame([], $this->mailQueue());

    // Even if something called the helper past the form.
    $this->assertFalse(myapi_payment_receipt_resend_mail(31, $address));
    $this->assertSame([], $this->mailQueue());
    $this->assertNull($this->storedReceipt()->mail_status ?? NULL, 'the row is not written');
  }

  public static function invalidAddresses() {
    return [
      'no domain'     => ['maria@'],
      'no at'         => ['maria.example.com'],
      'two addresses' => ['a@example.com, b@example.com'],
      'a header'      => ["a@example.com\nBcc: b@example.com"],
      'a display name' => ['María <maria@example.com>'],
    ];
  }

  public function testAValidAddressPassesTheFormValidation() {
    $form_state = ['values' => ['receipt_id' => 31, 'mail' => '  otra@example.com ']];

    myapi_payment_receipts_admin_resend_form_validate([], $form_state);

    $this->assertSame([], $GLOBALS['myapi_test_form_errors']);
  }

  /**
   * The whole resend: one mail item to the new address, the row 'queued' with
   * it, the message, the watchdog entry and the way back.
   */
  public function testTheSubmitEnqueuesTheMailToTheNewAddress() {
    $row = $this->receiptRow(['mail_to' => 'maria@example.com', 'mail_status' => 'sent', 'mail_time' => 1]);
    $this->seedDetail([$row]);
    $this->storePdf();
    $GLOBALS['myapi_test_users'][8]['language'] = 'en';
    $GLOBALS['user'] = (object) ['uid' => 3];
    $form_state = ['values' => ['receipt_id' => 31, 'mail' => ' otra@example.com ']];

    myapi_payment_receipts_admin_resend_form_submit([], $form_state);

    $items = $this->mailQueue();
    $this->assertCount(1, $items);
    $this->assertSame('payment_receipt', $items[0]['key']);
    $this->assertSame('otra@example.com', $items[0]['to']);
    $this->assertSame(0, $items[0]['attempts']);
    $this->assertSame('myapi_payment_receipt_mail_result', $items[0]['result_callback']);
    $this->assertSame(31, $items[0]['params']['receipt_id']);
    $this->assertSame(900, $items[0]['params']['receipt_fid'], 'the same PDF');
    $this->assertSame('en', $items[0]['params']['lang'], 'the language of the payer, not of the operator');
    $this->assertSame('receipt-000277.pdf', $items[0]['params']['filename']);

    $stored = $this->storedReceipt();
    $this->assertSame('otra@example.com', $stored->mail_to);
    $this->assertSame('queued', $stored->mail_status);
    $this->assertSame(REQUEST_TIME, $stored->mail_time);

    $this->assertSame('admin/content/payment-receipts/31', $form_state['redirect']);
    $this->assertSame([['message' => 'Correo en cola para otra@example.com. Sale en un minuto.', 'type' => 'status']], $GLOBALS['myapi_test_messages']);

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_INFO, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertSame('Payment receipt 31: mail resent by user 3 to otra@example.com.', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * THE RESEND CHANGES WHERE ONE MAIL GOES, AND NOTHING ELSE.
   */
  public function testTheResendDoesNotTouchTheSnapshotThePdfOrTheStatus() {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();
    $before = (array) $this->storedReceipt();

    $this->assertTrue(myapi_payment_receipt_resend_mail(31, 'otra@example.com'));

    $after = (array) $this->storedReceipt();
    $this->assertSame($before['billing_snapshot'], $after['billing_snapshot']);
    $this->assertStringContainsString('maria@example.com', $after['billing_snapshot']);
    $this->assertStringNotContainsString('otra@example.com', $after['billing_snapshot']);

    unset($after['mail_to'], $after['mail_status'], $after['mail_time'], $before['mail_to'], $before['mail_status'], $before['mail_time']);
    $this->assertSame($before, $after, 'only the three mail columns are written');
    $this->assertSame([], myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE), 'the push is not sent again');
  }

  /**
   * The receipt was voided between the page load and the submit.
   */
  public function testTheSubmitOfAReceiptThatMayNoLongerBeResentEnqueuesNothingAndSaysSo() {
    $this->seedDetail([$this->receiptRow(['status' => 'voided'])]);
    $this->storePdf();
    $form_state = ['values' => ['receipt_id' => 31, 'mail' => 'otra@example.com']];

    myapi_payment_receipts_admin_resend_form_submit([], $form_state);

    $this->assertSame([], $this->mailQueue());
    $this->assertSame('error', $GLOBALS['myapi_test_messages'][0]['type']);
    $this->assertStringContainsString('No se pudo poner el correo en cola', $GLOBALS['myapi_test_messages'][0]['message']);
    $this->assertSame('admin/content/payment-receipts/31', $form_state['redirect']);
    $this->assertNull($this->storedReceipt()->mail_status ?? NULL);
  }

  public function testAResendThatCannotBeEnqueuedDoesNotThrowAndIsLoggedWithTheOperator() {
    $this->seedDetail([$this->receiptRow()]);
    $this->storePdf();
    $GLOBALS['myapi_test_queue_create_fails'] = [MYAPI_MAIL_QUEUE];
    $GLOBALS['user'] = (object) ['uid' => 3];

    $this->assertFalse(myapi_payment_receipt_resend_mail(31, 'otra@example.com'));

    $this->assertSame('failed', $this->storedReceipt()->mail_status);
    $last = end($GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $last['severity']);
    $this->assertStringContainsString('the resend by user 3 to otra@example.com could not be enqueued', $last['text']);
  }

  /* -------------------------------------------------------------------------
   * The detail: what is read.
   * ---------------------------------------------------------------------- */

  private function seedDetail(array $receipts) {
    myapi_test_db_seed(['myapi_payment_receipts' => $receipts]);
    myapi_test_node_seed([
      12   => ['nid' => 12, 'type' => 'condominio', 'title' => 'Edificio El Sáuco'],
      5012 => ['nid' => 5012, 'type' => 'pagos', 'title' => 'Pago', 'field_vivienda' => [LANGUAGE_NONE => [['target_id' => 77]]]],
      77   => ['nid' => 77, 'type' => 'vivienda', 'title' => 'VIV-0302', 'field_nombre_vivienda' => [LANGUAGE_NONE => [['value' => 'Torre B 302']]]],
    ]);
    myapi_test_file_seed([900 => ['fid' => 900, 'uri' => self::PDF_URI]]);
    // The managed file exists; the file on disk does not, until storePdf().
    $GLOBALS['myapi_test_realpath_map'][self::PDF_URI] = sys_get_temp_dir() . '/myapi-receipt-not-stored.pdf';
    $GLOBALS['myapi_test_users'] = [8 => ['uid' => 8, 'name' => 'apena', 'mail' => 'ana.pena@example.com']];
    $GLOBALS['myapi_test_profile_fields'] = ['first_name' => 'Ana', 'last_name' => 'Peña'];
  }

  public function testAnUnknownReceiptLoadsNothing() {
    $this->seedDetail([$this->receiptRow()]);

    $this->assertNull(myapi_payment_receipts_admin_detail_load(999));
  }

  public function testTheDetailResolvesEverythingTheReceiptPointsAt() {
    $this->seedDetail([$this->receiptRow()]);

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertSame(31, (int) $detail['receipt']->id);
    $this->assertSame('Edificio El Sáuco', $detail['condominium_title']);
    $this->assertStringEndsWith('payment_receipts/12/000277.pdf', $detail['pdf_url']);
    $this->assertSame(['nid' => 5012, 'can_edit' => TRUE], $detail['payment']);
    $this->assertSame(['nid' => 77, 'name' => 'Torre B 302', 'can_edit' => TRUE], $detail['unit']);
    $this->assertSame(['uid' => 8, 'name' => 'Ana Peña'], $detail['payer']);
    $this->assertSame([], $detail['versions']);
  }

  /**
   * The links keep respecting node access: a reader who cannot edit the
   * payment gets its page, not its form.
   */
  public function testCanEditIsDrupalsOwnNodeAccess() {
    $this->seedDetail([$this->receiptRow()]);
    $GLOBALS['myapi_test_node_access']['update:5012'] = FALSE;

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertFalse($detail['payment']['can_edit']);
    $this->assertTrue($detail['unit']['can_edit']);
    $this->assertSame(
      '<a href="/node/5012">#5012</a>',
      myapi_payment_receipts_admin_detail_payment_markup($detail['receipt'], $detail['payment'])
    );
  }

  /**
   * Nothing the receipt points at is required to exist.
   */
  public function testAReceiptOutlivesItsPaymentItsFileAndItsPayer() {
    $this->seedDetail([$this->receiptRow(['payment_nid' => 6000, 'condominium_nid' => 13, 'pdf_fid' => 901, 'payer_uid' => 9])]);

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertNull($detail['condominium_title']);
    $this->assertNull($detail['pdf_url']);
    $this->assertNull($detail['payment']);
    $this->assertNull($detail['unit']);
    $this->assertSame(['uid' => 9, 'name' => NULL], $detail['payer']);

    $flat = $this->flatten(myapi_payment_receipts_admin_detail_build($detail));
    $this->assertStringContainsString('Pago eliminado (#6000)', $flat);
    $this->assertStringContainsString('Usuario eliminado (#9)', $flat);
    $this->assertStringContainsString('PDF no disponible', $flat);
  }

  public function testAReceiptWithoutPayerOrPdf() {
    $this->seedDetail([$this->receiptRow(['payer_uid' => NULL, 'pdf_fid' => NULL, 'status' => 'pending'])]);

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertNull($detail['payer']);
    $this->assertNull($detail['pdf_url']);
    $this->assertStringContainsString('Sin usuario', $this->flatten(myapi_payment_receipts_admin_detail_build($detail)));
  }

  /**
   * The unit falls back to its title, and a payer with an empty profile to
   * the account name.
   */
  public function testTheNamesFallBack() {
    $this->seedDetail([$this->receiptRow()]);
    $GLOBALS['myapi_test_nodes'][77]->field_nombre_vivienda = [];
    unset($GLOBALS['myapi_test_profile_fields']);

    $detail = myapi_payment_receipts_admin_detail_load(31);

    $this->assertSame('VIV-0302', $detail['unit']['name']);
    $this->assertSame('apena', $detail['payer']['name']);
  }

  /**
   * The other versions are the rows of the SAME payment, the receipt itself
   * left out, highest version first.
   */
  public function testTheOtherVersionsAreTheRestOfThePaymentsRows() {
    $this->seedDetail([
      $this->receiptRow(['id' => 31, 'version' => 1, 'status' => 'voided']),
      $this->receiptRow(['id' => 32, 'version' => 2, 'status' => 'voided']),
      $this->receiptRow(['id' => 33, 'version' => 3]),
      $this->receiptRow(['id' => 40, 'payment_nid' => 7000]),
    ]);

    $detail = myapi_payment_receipts_admin_detail_load(33);
    $this->assertSame([32, 31], array_map('intval', array_column($detail['versions'], 'id')));

    $build = myapi_payment_receipts_admin_detail_build($detail);
    $this->assertSame('<a href="/admin/content/payment-receipts/32">2</a>', $build['versions']['#rows'][0][0]);
    $this->assertSame('<a href="/admin/content/payment-receipts/31">1</a>', $build['versions']['#rows'][1][0]);

    $this->assertSame([], myapi_payment_receipts_admin_detail_load(40)['versions']);
  }

  /* -------------------------------------------------------------------------
   * The CSV.
   * ---------------------------------------------------------------------- */

  /**
   * 2026-12-07 12:00:00, for the file name.
   */
  private function now() {
    return mktime(12, 0, 0, 12, 7, 2026);
  }

  /**
   * Splits a captured download into rows of cells, checking the BOM on the
   * way. No fixture value holds a line break, so one line is one row.
   */
  private function parseCsv($output) {
    $this->assertSame("\xEF\xBB\xBF", substr($output, 0, 3), 'UTF-8 BOM first');

    $lines = array_filter(explode("\n", substr($output, 3)), 'strlen');

    return array_values(array_map(function ($line) {
      return str_getcsv($line, ',', '"', '');
    }, $lines));
  }

  /**
   * The six labels follow the snapshot keys, so a CSV column can never sit
   * over another key's value.
   */
  public function testTheBillingLabelsFollowTheSnapshotKeys() {
    $this->assertSame(MYAPI_PAYMENT_BILLING_KEYS, array_keys(myapi_payment_receipts_admin_billing_labels()));
  }

  public function testTheCsvHeaderIsTheFifteenColumnsInOrder() {
    $this->assertSame([
      'Número', 'Versión', 'Estado', 'Emitido', 'Condominio', 'Vivienda', 'Pago', 'Referencia',
      'Nombres', 'Apellidos', 'Cédula o RUC', 'Correo', 'Dirección', 'Teléfono', 'PDF',
    ], myapi_payment_receipts_admin_csv_header());
  }

  /**
   * Raw values: the bare number and nid, and the six snapshot values each in
   * its own cell.
   */
  public function testACsvRowCarriesTheSnapshotInSixCells() {
    $this->assertSame([
      '277', '1', 'Generado', '03/12/2026 09:05', 'Edificio El Sáuco', 'Torre B 302', '5012', 'ABC-9',
      'María', 'Muñoz', '0102030405', 'maria@example.com', 'Av. Solano 1-23', '0991234567', 'Sí',
    ], myapi_payment_receipts_admin_csv_row($this->row()));
  }

  /**
   * A missing value is an empty cell, never the screen's dash — and a broken
   * snapshot is six of them.
   */
  public function testAMissingCsvValueIsAnEmptyCell() {
    $cells = myapi_payment_receipts_admin_csv_row($this->row([
      'condominium_title' => NULL,
      'payment_id'        => NULL,
      'reference'         => NULL,
      'unit_name'         => NULL,
      'unit_title'        => NULL,
      'pdf_fid'           => NULL,
      'billing_snapshot'  => '{broken',
    ]));

    $this->assertCount(15, $cells);
    $this->assertSame(['', ''], array_slice($cells, 4, 2));
    $this->assertSame('5012', $cells[6], 'the nid survives the payment');
    $this->assertSame(['', '', '', '', '', '', ''], array_slice($cells, 7, 7));
    $this->assertSame('No', $cells[14]);
    $this->assertNotContains('—', $cells);
  }

  public function testACsvRowIsNotHtmlEscaped() {
    $cells = myapi_payment_receipts_admin_csv_row($this->row([
      'reference'        => 'A & B <x>',
      'status'           => 'archived',
      'billing_snapshot' => json_encode(['last_name' => "O'Brien"]),
    ]));

    $this->assertSame('A & B <x>', $cells[7]);
    $this->assertSame('archived', $cells[2], 'an unknown status prints raw');
    $this->assertSame("O'Brien", $cells[9]);
  }

  /**
   * The snapshot and the reference come from residents: a cell that a
   * spreadsheet would run as a formula gets a leading apostrophe.
   */
  public function testFormulaTriggersAreNeutralised() {
    $cells = myapi_payment_receipts_admin_csv_row($this->row([
      'reference'        => '=HYPERLINK("http://x")',
      'unit_name'        => '@unit',
      'billing_snapshot' => json_encode(['first_name' => '+1+1', 'last_name' => '-2', 'address' => "\tx", 'phone' => '0991234567']),
    ]));

    $this->assertSame("'=HYPERLINK(\"http://x\")", $cells[7]);
    $this->assertSame("'@unit", $cells[5]);
    $this->assertSame("'+1+1", $cells[8]);
    $this->assertSame("'-2", $cells[9]);
    $this->assertSame("'\tx", $cells[12]);
    $this->assertSame('0991234567', $cells[13]);
  }

  public function testTheCsvFilenameCarriesTheMinute() {
    $this->assertSame('comprobantes-20261207-1200.csv', myapi_payment_receipts_admin_csv_filename($this->now()));
  }

  /**
   * The download: its headers, the BOM, the header row and one row per
   * filtered receipt, in the list's order, and it ends the request.
   */
  public function testTheCsvDownloadStreamsTheFilteredReceipts() {
    myapi_test_db_seed(['myapi_payment_receipts' => [
      $this->receiptRow(['id' => 31, 'status' => 'voided']),
      $this->receiptRow(['id' => 32, 'version' => 2]),
      $this->receiptRow(['id' => 33, 'number' => 300, 'status' => 'voided', 'created' => mktime(9, 0, 0, 12, 4, 2026)]),
    ]]);

    $result = myapi_test_capture(function () {
      myapi_payment_receipts_admin_csv_send($this->noFilters(['status' => 'voided']), $this->now());
    });

    $this->assertTrue($result['exited']);
    $this->assertSame('text/csv; charset=utf-8', $result['headers']['Content-Type']);
    $this->assertSame('attachment; filename="comprobantes-20261207-1200.csv"', $result['headers']['Content-Disposition']);
    $this->assertStringContainsString('no-store', $result['headers']['Cache-Control']);

    $rows = $this->parseCsv($result['output']);
    $this->assertCount(3, $rows, 'header + the two voided receipts');
    $this->assertSame(myapi_payment_receipts_admin_csv_header(), $rows[0]);
    $this->assertSame(['300', '277'], [$rows[1][0], $rows[2][0]]);
    $this->assertSame('Muñoz', $rows[2][9]);
  }

  /**
   * The security code verifies a receipt: it must not circulate in
   * spreadsheets (decision 22). Neither as a column nor as a value.
   */
  public function testTheCsvNeverCarriesTheSecurityCode() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    $result = myapi_test_capture(function () {
      myapi_payment_receipts_admin_csv_send($this->noFilters(), $this->now());
    });

    $this->assertStringNotContainsString('ABCDEFGHJKLMNPQRSTUV', $result['output']);
    $this->assertStringNotContainsStringIgnoringCase('seguridad', $result['output']);
    $this->assertNotContains('security_code', myapi_test_db_queries('myapi_payment_receipts')[0]['fields']);
  }

  /**
   * Commas, quotes and a backslash before a quote survive the round trip.
   */
  public function testTheCsvQuotesAwkwardValues() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow(['fre.field_referencia_value' => 'a,b "c" d\\"e'])]]);

    $result = myapi_test_capture(function () {
      myapi_payment_receipts_admin_csv_send($this->noFilters(), $this->now());
    });

    $this->assertSame('a,b "c" d\\"e', $this->parseCsv($result['output'])[1][7]);
  }

  /**
   * Every version is exported, by ranged reads of 500 and with no pager.
   */
  public function testTheCsvReadsEveryReceiptInBatchesOfFiveHundred() {
    $rows = [];
    for ($id = 1; $id <= 501; $id++) {
      $rows[] = $this->receiptRow(['id' => $id, 'number' => $id]);
    }
    myapi_test_db_seed(['myapi_payment_receipts' => $rows]);

    $result = myapi_test_capture(function () {
      myapi_payment_receipts_admin_csv_send($this->noFilters(), $this->now());
    });

    $csv = $this->parseCsv($result['output']);
    $this->assertCount(502, $csv);
    $this->assertSame('501', $csv[1][0]);
    $this->assertSame('1', $csv[501][0]);

    $queries = myapi_test_db_queries('myapi_payment_receipts');
    $this->assertSame([['start' => 0, 'length' => 500], ['start' => 500, 'length' => 500]], array_column($queries, 'range'));
    $this->assertSame([], $queries[0]['extenders']);
  }

  public function testAnEmptyCsvHasOnlyTheHeaderRow() {
    $result = myapi_test_capture(function () {
      myapi_payment_receipts_admin_csv_send($this->noFilters(), $this->now());
    });

    $this->assertSame([myapi_payment_receipts_admin_csv_header()], $this->parseCsv($result['output']));
  }

  /**
   * The button sends the active filters and leaves the unset ones out.
   */
  public function testTheCsvLinkCarriesOnlyTheActiveFilters() {
    $this->assertSame([], myapi_payment_receipts_admin_csv_query($this->noFilters()));

    $_GET = ['status' => 'voided', 'number' => '277', 'user' => 'xyz', 'condominium' => '99'];
    $this->assertSame(
      ['number' => '277', 'user' => 'xyz', 'status' => 'voided'],
      myapi_payment_receipts_admin_csv_query(myapi_payment_receipts_admin_list_filters($this->options))
    );
  }

  /**
   * 'Limpiar' links to the bare list: no query string, whatever is filtered.
   */
  public function testTheClearLinkGoesToTheListWithoutFilters() {
    $_GET = ['status' => 'voided', 'user' => 'xyz', 'unit' => '302'];

    $this->assertSame(
      '<a href="/admin/content/payment-receipts">Limpiar</a>',
      myapi_payment_receipts_admin_clear_link()
    );
  }

  /**
   * Every filter survives the round trip through the CSV link, so the file
   * and the screen answer the same set.
   */
  public function testEveryFilterSurvivesTheCsvRoundTrip() {
    $_GET = [
      'payment'     => '123',
      'number'      => '277',
      'condominium' => '12',
      'unit'        => 'Torre',
      'user'        => 'Muñoz',
      'status'      => 'generated',
      'date_from'   => '2026-01-01',
      'date_to'     => '2026-12-31',
    ];
    $filters = myapi_payment_receipts_admin_list_filters($this->options);

    $_GET = myapi_payment_receipts_admin_csv_query($filters);
    $this->assertSame($filters, myapi_payment_receipts_admin_list_filters($this->options));
  }

  /* -------------------------------------------------------------------------
   * The notice of condominiums with incomplete receipt data (SPEC 151).
   * ---------------------------------------------------------------------- */

  /**
   * A condominium with RUC, address, phone and a real PNG logo.
   */
  private function completeCondominium($nid, $title, $fid) {
    $path = tempnam(sys_get_temp_dir(), 'myapi_logo');
    file_put_contents($path, base64_decode(MYAPI_TEST_PNG_BASE64));
    $this->tempFiles[] = $path;
    $GLOBALS['myapi_test_files'][$fid] = (object) ['fid' => $fid, 'uri' => $path];

    return [
      'nid'             => $nid,
      'type'            => 'condominio',
      'title'           => $title,
      'field_ruc'       => [LANGUAGE_NONE => [['value' => '1790012345001']]],
      'field_direccion' => [LANGUAGE_NONE => [['value' => 'Av. Amazonas N34-120']]],
      'field_telefono'  => [LANGUAGE_NONE => [['value' => '022345678']]],
      'field_logo'      => [LANGUAGE_NONE => [['fid' => $fid]]],
    ];
  }

  public function testTheIncompleteBlockDoesNotExistWhenEveryCondominiumIsComplete() {
    myapi_test_node_seed([
      12 => $this->completeCondominium(12, 'Edificio El Sáuco', 81),
      14 => $this->completeCondominium(14, 'Torres del Río', 82),
    ]);

    $this->assertSame([], myapi_condominium_receipt_list_block([12, 14]));
    $this->assertSame([], myapi_condominium_receipt_list_block([]));
  }

  public function testTheIncompleteBlockIsACollapsedFieldsetWithOneLinePerCondominium() {
    myapi_test_node_seed([
      12 => ['field_ruc' => []] + $this->completeCondominium(12, 'Edificio <i>El Sáuco</i>', 81),
      13 => $this->completeCondominium(13, 'Completo', 82),
      14 => ['nid' => 14, 'type' => 'condominio', 'title' => 'Torres del Río'],
    ]);
    $GLOBALS['myapi_test_node_access'] = ['update:12' => TRUE, 'update:14' => FALSE];

    $block = myapi_condominium_receipt_list_block([12, 13, 14, 99]);

    $this->assertSame('fieldset', $block['#type']);
    $this->assertSame('Condominios con datos incompletos (2)', $block['#title']);
    $this->assertTrue($block['#collapsible']);
    $this->assertTrue($block['#collapsed']);
    $this->assertContains('collapsed', $block['#attributes']['class']);
    $this->assertSame([
      '<a href="/node/12/edit">Edificio &lt;i&gt;El Sáuco&lt;/i&gt;</a>: RUC / Cédula',
      'Torres del Río: RUC / Cédula, Dirección, Teléfono, Logo',
    ], $block['list']['#items']);
    $this->assertSame([], $GLOBALS['myapi_test_messages'], 'text in the page, not a message');
  }

  /**
   * The page callback only assembles pieces around Drupal and is not run by
   * this suite, so its wiring is read from the source: without this, deleting
   * the block from the page would leave every test green.
   */
  public function testThePagePutsTheIncompleteBlockAboveTheFilters() {
    $function = new ReflectionFunction('myapi_payment_receipts_admin_page');
    $lines = array_slice(file($function->getFileName()), $function->getStartLine() - 1, $function->getEndLine() - $function->getStartLine() + 1);
    $source = implode('', $lines);

    $call = strpos($source, 'myapi_condominium_receipt_list_block(array_keys($condominium_options))');
    $block = strpos($source, '$build[\'condominium_receipt\']');
    $filters = strpos($source, '$build[\'filters\']');

    $this->assertNotFalse($call, 'the page builds the block from the condominiums of the filter');
    $this->assertNotFalse($block);
    $this->assertNotFalse($filters);
    $this->assertLessThan($filters, $block, 'the block goes above the filters');
  }

  public function testAFailureBuildingTheIncompleteBlockIsLoggedAndThePageGoesWithoutIt() {
    // A node whose title cannot be turned into a string breaks the line.
    myapi_test_node_seed([
      12 => ['nid' => 12, 'type' => 'condominio', 'title' => new stdClass()],
    ]);

    $this->assertSame([], myapi_condominium_receipt_list_block([12]));
    $this->assertStringContainsString('Condominium receipt list block failed', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

}
