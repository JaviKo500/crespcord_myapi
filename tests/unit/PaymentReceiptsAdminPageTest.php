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
require_once __DIR__ . '/../../includes/myapi.payment_receipts_admin.inc';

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

  protected function setUp(): void {
    $this->reset();
  }

  protected function tearDown(): void {
    $this->reset();
  }

  private function reset() {
    myapi_test_db_seed();
    myapi_test_static_reset();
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
   * A typed '%' or '_' is searched as itself, and the needle's backslash
   * reaches the column as a backslash.
   */
  public function testTypedWildcardsAreSearchedLiterally() {
    $this->assertSame('%50\%\_x%', myapi_payment_receipts_admin_like('50%_x'));
    $this->assertSame('%Mu\\\\u00f1oz%', myapi_payment_receipts_admin_like(myapi_payment_receipts_admin_snapshot_needle('Muñoz')));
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
      '000277',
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
   * No cell is a link in the list (decision 7).
   */
  public function testNoCellIsALink() {
    foreach (myapi_payment_receipts_admin_table_rows([$this->row()])[0] as $index => $cell) {
      $this->assertStringNotContainsString('<a ', $cell, 'cell ' . $index);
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

    $this->assertSame('000277', $cells[0]);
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

}
