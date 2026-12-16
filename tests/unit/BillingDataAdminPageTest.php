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
require_once __DIR__ . '/../../includes/myapi.billing_data_admin.inc';

/**
 * Unit tests for the back-office list of the app's billing data (SPEC 152):
 * includes/myapi.billing_data_admin.inc.
 *
 * Same division of labour as PaymentReceiptsAdminPageTest, the page it is
 * modelled on: everything that DECIDES something — which filter applies, what
 * a cell says — is a pure helper and is tested here.
 *
 * The case worth more than it looks is the status default: this is the one
 * back-office list where "no parameter" is NOT "no filter". A status that
 * falls back to NULL instead of 'active' shows every deleted record on the
 * first load, and nothing fails.
 */
class BillingDataAdminPageTest extends TestCase {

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
      'id'                => 7,
      'uid'               => 45,
      'unit_nid'          => 302,
      'first_name'        => 'María',
      'last_name'         => 'Muñoz',
      'document_number'   => '0102030405',
      'email'             => 'maria@example.com',
      'address'           => 'Av. Solano 1-23',
      'phone'             => '0991234567',
      'status'            => 'active',
      'changed'           => mktime(9, 5, 0, 12, 3, 2026),
      'user_name'         => 'mmunoz',
      'unit_id'           => 302,
      'unit_title'        => 'vivienda-302',
      'unit_name'         => 'Torre B 302',
      'condominium_title' => 'Edificio El Sáuco',
    ]);
  }

  /* -------------------------------------------------------------------------
   * The status catalogue.
   * ---------------------------------------------------------------------- */

  /**
   * The keys are spelled out instead of read from the constants: the catalogue
   * must follow the stored values, and this is what notices a fourth one.
   */
  public function testTheThreeStatusesHaveALabel() {
    $this->assertSame([
      'active'   => 'Activo (se usa en los comprobantes)',
      'inactive' => 'Guardado, sin usar',
      'deleted'  => 'Eliminado por el usuario',
    ], myapi_billing_data_admin_status_options());

    $this->assertSame('Guardado, sin usar', myapi_billing_data_admin_status_label('inactive'));
  }

  public function testAnUnknownStatusPrintsRaw() {
    $this->assertSame('archived', myapi_billing_data_admin_status_label('archived'));
    $this->assertSame('&lt;b&gt;', myapi_billing_data_admin_status_label('<b>'));
    $this->assertSame('—', myapi_billing_data_admin_status_label(NULL));
  }

  /* -------------------------------------------------------------------------
   * The GET filters.
   * ---------------------------------------------------------------------- */

  public function testTheValidFiltersPassThrough() {
    $_GET = [
      'condominium' => '12',
      'unit'        => '  Torre B 302 ',
      'user'        => ' Muñoz',
      'status'      => 'deleted',
    ];

    $this->assertSame([
      'condominium' => 12,
      'unit'        => 'Torre B 302',
      'user'        => 'Muñoz',
      'status'      => 'deleted',
    ], myapi_billing_data_admin_list_filters($this->options), 'the id is an int, the texts are trimmed');
  }

  /**
   * Decision 2: the bare page lists the active records only.
   */
  public function testWithoutAStatusTheListShowsTheActiveRecords() {
    $this->assertSame([
      'condominium' => NULL,
      'unit'        => NULL,
      'user'        => NULL,
      'status'      => 'active',
    ], myapi_billing_data_admin_list_filters($this->options));
  }

  public function testStatusAllDoesNotFilter() {
    $_GET = ['status' => 'all'];
    $this->assertNull(myapi_billing_data_admin_list_filters($this->options)['status']);
  }

  public function testEachStatusKeyFiltersByItself() {
    foreach (['active', 'inactive', 'deleted'] as $status) {
      $_GET = ['status' => $status];
      $this->assertSame($status, myapi_billing_data_admin_list_filters($this->options)['status']);
    }
  }

  /**
   * Garbage is "the parameter is not there", which for the status means the
   * default and not "everything".
   */
  public function testAnUnknownStatusIsTreatedAsAbsent() {
    foreach (['xyz', 'ACTIVE', 'ALL', '', ' all'] as $status) {
      $_GET = ['status' => $status];
      $this->assertSame('active', myapi_billing_data_admin_list_filters($this->options)['status'], var_export($status, TRUE));
    }
  }

  public function testEveryMalformedFilterFallsBackToNoFilter() {
    $_GET = [
      'condominium' => '99',
      'unit'        => '   ',
      'user'        => str_repeat('a', 65),
    ];
    $filters = myapi_billing_data_admin_list_filters($this->options);
    $this->assertNull($filters['condominium'], 'a condominium outside the options');
    $this->assertNull($filters['unit']);
    $this->assertNull($filters['user']);

    foreach (['abc', '-1', '0', '12.5'] as $condominium) {
      $_GET = ['condominium' => $condominium];
      $this->assertNull(myapi_billing_data_admin_list_filters($this->options)['condominium'], $condominium);
    }
  }

  /**
   * ?status[]=deleted and friends: an array never reaches a string function.
   */
  public function testArrayFiltersAreIgnoredWithoutAFatal() {
    $_GET = [
      'condominium' => ['12'],
      'unit'        => ['x'],
      'user'        => ['x'],
      'status'      => ['deleted'],
    ];

    $this->assertSame([
      'condominium' => NULL,
      'unit'        => NULL,
      'user'        => NULL,
      'status'      => 'active',
    ], myapi_billing_data_admin_list_filters($this->options));
  }

  /**
   * Trimmed, 1–64 characters, counted as characters and not bytes.
   */
  public function testTheTextFiltersAreTrimmedAndAcceptUpToSixtyFourCharacters() {
    foreach (['unit', 'user'] as $key) {
      $_GET = [$key => "  " . str_repeat('ñ', 64) . "\t"];
      $this->assertSame(str_repeat('ñ', 64), myapi_billing_data_admin_list_filters($this->options)[$key], $key);

      $_GET = [$key => str_repeat('a', 65)];
      $this->assertNull(myapi_billing_data_admin_list_filters($this->options)[$key], $key);
    }
  }

  /* -------------------------------------------------------------------------
   * The table.
   * ---------------------------------------------------------------------- */

  public function testTheHeaderHasTheEightColumnsInOrder() {
    $this->assertSame(
      ['Usuario', 'Condominio', 'Vivienda', 'Facturar a', 'Contacto', 'Dirección', 'Estado', 'Actualizado'],
      myapi_billing_data_admin_table_header()
    );
  }

  public function testARowCarriesTheEightCells() {
    $this->assertSame([[
      '<a href="/user/45">mmunoz</a>',
      'Edificio El Sáuco',
      'Torre B 302',
      'María Muñoz (0102030405)',
      'maria@example.com<br />0991234567',
      'Av. Solano 1-23',
      'Activo (se usa en los comprobantes)',
      '03/12/2026 09:05',
    ]], myapi_billing_data_admin_table_rows([$this->row()]));
  }

  /**
   * Every join is LEFT: a record whose owner, unit or condominium is gone
   * keeps its row and says what is missing.
   */
  public function testARecordOutlivesItsUserItsUnitAndItsCondominium() {
    $cells = myapi_billing_data_admin_table_rows([
      $this->row([
        'user_name'         => NULL,
        'unit_id'           => NULL,
        'unit_title'        => NULL,
        'unit_name'         => NULL,
        'condominium_title' => NULL,
      ]),
    ])[0];

    $this->assertSame('Usuario eliminado (#45)', $cells[0]);
    $this->assertSame('—', $cells[1]);
    $this->assertSame('Vivienda eliminada (#302)', $cells[2]);
  }

  public function testTheUnitFallsBackToTheNodeTitle() {
    foreach ([NULL, ''] as $name) {
      $cells = myapi_billing_data_admin_table_rows([$this->row(['unit_name' => $name])])[0];
      $this->assertSame('vivienda-302', $cells[2]);
    }
  }

  /**
   * address and phone default to '' in the schema: each missing value is a
   * dash of its own.
   */
  public function testTheMissingContactAndAddressAreDashes() {
    $cells = myapi_billing_data_admin_table_rows([$this->row(['phone' => '', 'address' => ''])])[0];
    $this->assertSame('maria@example.com<br />—', $cells[4]);
    $this->assertSame('—', $cells[5]);

    $cells = myapi_billing_data_admin_table_rows([$this->row(['email' => '', 'phone' => ''])])[0];
    $this->assertSame('—<br />—', $cells[4]);
  }

  public function testAStatusOutsideTheCatalogueShowsRaw() {
    $cells = myapi_billing_data_admin_table_rows([$this->row(['status' => 'archived'])])[0];
    $this->assertSame('archived', $cells[6]);
  }

  /**
   * The account is the only thing to follow from here (acceptance criterion):
   * no detail page, no link to the unit or the condominium.
   */
  public function testOnlyTheUserIsALink() {
    $cells = myapi_billing_data_admin_table_rows([$this->row()])[0];

    $this->assertSame('<a href="/user/45">mmunoz</a>', $cells[0]);
    foreach (array_slice($cells, 1, NULL, TRUE) as $index => $cell) {
      $this->assertStringNotContainsString('<a ', $cell, 'cell ' . $index);
    }

    $cells = myapi_billing_data_admin_table_rows([$this->row(['user_name' => NULL])])[0];
    foreach ($cells as $index => $cell) {
      $this->assertStringNotContainsString('<a ', $cell, 'cell ' . $index);
    }
  }

  /**
   * Every value was typed in the app by a resident.
   */
  public function testAScriptInAnyTypedValueIsEscaped() {
    $script = '<script>alert(1)</script>';
    $cells = myapi_billing_data_admin_table_rows([
      $this->row([
        'user_name'         => $script,
        'condominium_title' => $script,
        'unit_name'         => $script,
        'first_name'        => $script,
        'last_name'         => $script,
        'document_number'   => '<b>1</b>',
        'email'             => $script,
        'phone'             => $script,
        'address'           => $script,
        'status'            => $script,
      ]),
    ])[0];

    foreach ($cells as $index => $cell) {
      $this->assertStringNotContainsString('<script', $cell, 'cell ' . $index);
      $this->assertStringNotContainsString('<b>', $cell, 'cell ' . $index);
    }
    $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $cells[5]);
    $this->assertStringContainsString('&lt;script&gt;', $cells[3]);
    $this->assertSame(
      '&lt;script&gt;alert(1)&lt;/script&gt;<br />&lt;script&gt;alert(1)&lt;/script&gt;',
      $cells[4],
      'the only markup of the contact cell is its own line break'
    );
  }

  /* -------------------------------------------------------------------------
   * The query.
   * ---------------------------------------------------------------------- */

  /**
   * A {myapi_receipt_billing_data} fixture row. The columns a filter reads
   * through a join are seeded under their QUALIFIED names; the rest under the
   * alias the row helpers read.
   */
  private function record(array $overrides = []) {
    return $overrides + [
      'id'                => 7,
      'uid'               => 45,
      'unit_nid'          => 302,
      'first_name'        => 'María',
      'last_name'         => 'Muñoz',
      'document_number'   => '0102030405',
      'email'             => 'maria@example.com',
      'address'           => 'Av. Solano 1-23',
      'phone'             => '0991234567',
      'status'            => 'active',
      'created'           => mktime(9, 0, 0, 12, 1, 2026),
      'changed'           => mktime(9, 5, 0, 12, 3, 2026),
      'unit_id'           => 302,
      'condominium_title' => 'Edificio El Sáuco',
      'u.name'                          => 'apena',
      'u.mail'                          => 'ana.pena@example.com',
      'nv.title'                        => 'VIV-0302',
      'fnv.field_nombre_vivienda_value' => 'Torre B 302',
      'fc.field_condominio_target_id'   => 12,
    ];
  }

  private function noFilters(array $overrides = []) {
    return $overrides + ['condominium' => NULL, 'unit' => NULL, 'user' => NULL, 'status' => NULL];
  }

  private function pageIds(array $filters) {
    return array_map('intval', array_column(myapi_billing_data_admin_fetch_page($this->noFilters($filters)), 'id'));
  }

  /**
   * The base table is not {node} and both roles see every condominium, so the
   * query carries no node_access tag.
   */
  public function testThePageQueryHasThePagerAndNoNodeAccessTag() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [$this->record()]]);

    myapi_billing_data_admin_fetch_page($this->noFilters());

    $query = myapi_test_db_queries('myapi_receipt_billing_data')[0];
    $this->assertSame([], $query['tags']);
    $this->assertSame(['PagerDefault'], $query['extenders']);
    $this->assertSame(['start' => 0, 'length' => 20], $query['range']);
  }

  public function testEveryJoinIsLeft() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [$this->record()]]);

    myapi_billing_data_admin_fetch_page($this->noFilters());

    $joins = myapi_test_db_queries('myapi_receipt_billing_data')[0]['joins'];
    $this->assertSame(['u', 'nv', 'fnv', 'fc', 'nc'], array_column($joins, 'alias'));
    $this->assertSame(['LEFT'], array_values(array_unique(array_column($joins, 'type'))));
  }

  /**
   * The record changed last comes first; on a tie, the higher id.
   */
  public function testTheOrderIsChangedThenIdDescending() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [
      $this->record(['id' => 1, 'changed' => mktime(9, 0, 0, 12, 3, 2026)]),
      $this->record(['id' => 2, 'changed' => mktime(9, 0, 0, 12, 1, 2026)]),
      $this->record(['id' => 3, 'changed' => mktime(9, 0, 0, 12, 3, 2026)]),
    ]]);

    $this->assertSame([3, 1, 2], $this->pageIds([]));
  }

  /**
   * The fetched rows are the ones the table helpers read.
   */
  public function testAFetchedRowFeedsTheTable() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [$this->record()]]);

    $this->assertSame([[
      '<a href="/user/45">apena</a>',
      'Edificio El Sáuco',
      'Torre B 302',
      'María Muñoz (0102030405)',
      'maria@example.com<br />0991234567',
      'Av. Solano 1-23',
      'Activo (se usa en los comprobantes)',
      '03/12/2026 09:05',
    ]], myapi_billing_data_admin_table_rows(myapi_billing_data_admin_fetch_page($this->noFilters())));
  }

  public function testTheCondominiumAndStatusFiltersAreExact() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [
      $this->record(['id' => 1]),
      $this->record(['id' => 2, 'fc.field_condominio_target_id' => 14, 'status' => 'deleted']),
      $this->record(['id' => 3, 'status' => 'inactive']),
    ]]);

    $this->assertSame([3, 2, 1], $this->pageIds([]), 'no status filter: every record');
    $this->assertSame([2], $this->pageIds(['condominium' => 14]));
    $this->assertSame([1], $this->pageIds(['status' => 'active']));
    $this->assertSame([2], $this->pageIds(['status' => 'deleted']));
    $this->assertSame([3], $this->pageIds(['condominium' => 12, 'status' => 'inactive']));
    $this->assertSame([], $this->pageIds(['condominium' => 14, 'status' => 'active']));

    $this->pageIds(['condominium' => 14]);
    $queries = myapi_test_db_queries('myapi_receipt_billing_data');
    $this->assertSame('fc.field_condominio_target_id', end($queries)['conditions'][0]['field']);
  }

  /**
   * The bare page end to end: the default status reaches the query.
   */
  public function testTheBarePageFetchesOnlyTheActiveRecords() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [
      $this->record(['id' => 1]),
      $this->record(['id' => 2, 'status' => 'inactive']),
      $this->record(['id' => 3, 'status' => 'deleted']),
    ]]);

    $ids = function () {
      return array_map('intval', array_column(
        myapi_billing_data_admin_fetch_page(myapi_billing_data_admin_list_filters($this->options)),
        'id'
      ));
    };

    $this->assertSame([1], $ids());
    $_GET = ['status' => 'xyz'];
    $this->assertSame([1], $ids());
    $_GET = ['status' => 'all'];
    $this->assertSame([3, 2, 1], $ids());
  }

  /**
   * The unit is searched in its title and in its name.
   */
  public function testTheUnitFilterSearchesTheTitleAndTheName() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [
      $this->record(['id' => 1]),
      $this->record(['id' => 2, 'fc.field_condominio_target_id' => 14]),
      $this->record(['id' => 3, 'nv.title' => 'VIV-0101', 'fnv.field_nombre_vivienda_value' => 'Torre A 101']),
    ]]);

    $this->assertSame([2, 1], $this->pageIds(['unit' => 'Torre B']));
    $this->assertSame([3], $this->pageIds(['unit' => 'VIV-0101']));
    $this->assertSame([1], $this->pageIds(['unit' => '302', 'condominium' => 12]));

    $group = myapi_test_db_queries('myapi_receipt_billing_data')[0]['conditions'][0]['group'];
    $this->assertSame('OR', $group->conjunction());
    $this->assertSame(['nv.title', 'fnv.field_nombre_vivienda_value'], array_column($group->conditions(), 'field'));
  }

  /**
   * One box, six columns: the account that saved the record and the person
   * it bills to.
   */
  public function testTheUserFilterSearchesTheAccountAndTheBilledPerson() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [
      // Saved by the account of Ana Peña, bills to María Muñoz.
      $this->record(['id' => 1]),
      // The owner's account is gone.
      $this->record([
        'id' => 2, 'first_name' => 'José', 'last_name' => 'Ordóñez', 'document_number' => '1717171717',
        'email' => 'jose@correo.ec', 'u.name' => NULL, 'u.mail' => NULL,
      ]),
    ]]);

    $this->assertSame([1], $this->pageIds(['user' => 'apena']), 'the account name');
    $this->assertSame([1], $this->pageIds(['user' => 'ana.pena@']), 'the account mail');
    $this->assertSame([1], $this->pageIds(['user' => 'María']), 'the first names');
    $this->assertSame([2], $this->pageIds(['user' => 'Ordóñez']), 'the last names');
    $this->assertSame([2], $this->pageIds(['user' => '171717']), 'the document');
    $this->assertSame([2], $this->pageIds(['user' => 'correo.ec']), 'the billing email');
    $this->assertSame([], $this->pageIds(['user' => 'Zambrano']));
    $this->assertSame([], $this->pageIds(['user' => 'Solano']), 'the address is not searched');

    $group = myapi_test_db_queries('myapi_receipt_billing_data')[0]['conditions'][0]['group'];
    $this->assertSame('OR', $group->conjunction());
    $this->assertSame(
      ['u.name', 'u.mail', 'b.first_name', 'b.last_name', 'b.document_number', 'b.email'],
      array_column($group->conditions(), 'field')
    );
  }

  /**
   * A typed '%' or '_' is the character, not a wildcard: 'a_b' must not find
   * 'axb', and '%' must not find everything.
   */
  public function testTypedWildcardsAreSearchedLiterally() {
    myapi_test_db_seed(['myapi_receipt_billing_data' => [$this->record()]]);

    foreach (['unit' => ['nv.title', 'fnv.field_nombre_vivienda_value'], 'user' => ['u.name', 'u.mail', 'b.first_name', 'b.last_name', 'b.document_number', 'b.email']] as $key => $fields) {
      myapi_billing_data_admin_fetch_page($this->noFilters([$key => '50%_a\\']));

      $queries = myapi_test_db_queries('myapi_receipt_billing_data');
      $conditions = end($queries)['conditions'][0]['group']->conditions();
      $this->assertSame($fields, array_column($conditions, 'field'));
      foreach ($conditions as $condition) {
        $this->assertSame('LIKE', $condition['operator'], $key);
        $this->assertSame('%50\\%\\_a\\\\%', $condition['value'], $key);
      }
    }
  }

  /* -------------------------------------------------------------------------
   * The filter form and the page.
   * ---------------------------------------------------------------------- */

  /**
   * The page shows document numbers, emails and addresses of every user: the
   * route must keep the access of the financial back office (decision 6).
   * ModuleContractTest only asks for SOME access callback.
   */
  public function testTheRouteHasTheAccessOfTheFinancialBackOffice() {
    $items = myapi_menu();

    $route = $items['admin/content/billing-data'];
    $this->assertSame('myapi_payments_admin_access', $route['access callback']);
    $this->assertSame($items['admin/content/payment-receipts']['access callback'], $route['access callback']);
    $this->assertSame('myapi_billing_data_admin_page', $route['page callback']);
    $this->assertSame('includes/myapi.billing_data_admin.inc', $route['file']);
    $this->assertSame(MENU_NORMAL_ITEM, $route['type']);
    $this->assertSame('Datos de facturación', $route['title']);
  }

  public function testTheClearLinkGoesToTheListWithoutFilters() {
    $_GET = ['status' => 'all', 'user' => 'xyz', 'unit' => '302'];

    $this->assertSame(
      '<a href="/admin/content/billing-data">Limpiar</a>',
      myapi_billing_data_admin_clear_link()
    );
  }

  /**
   * "Todos" is a value of its own: an empty option would come back as "no
   * parameter", which here means 'active'.
   */
  public function testTheStatusSelectOffersTheThreeStatusesAndAll() {
    $state = [];
    $form = myapi_billing_data_admin_filter_form([], $state, $this->noFilters(['status' => 'active']), $this->options);

    $this->assertSame('get', $form['#method']);
    $this->assertSame(['active', 'inactive', 'deleted', 'all'], array_keys($form['status']['#options']));
    $this->assertSame('active', $form['status']['#default_value']);
    $this->assertSame(['', 12, 14], array_keys($form['condominium']['#options']));

    $form = myapi_billing_data_admin_filter_form([], $state, $this->noFilters(), $this->options);
    $this->assertSame('all', $form['status']['#default_value']);
  }

}
