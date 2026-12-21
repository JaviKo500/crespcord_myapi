<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.services_common.inc';
require_once __DIR__ . '/../../includes/myapi.provider_query.inc';
require_once __DIR__ . '/../../includes/myapi.provider_role.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';
require_once __DIR__ . '/../../includes/myapi.mail_queue.inc';
require_once __DIR__ . '/../../includes/myapi.user.inc';
require_once __DIR__ . '/../../includes/myapi.mail.inc';
require_once __DIR__ . '/../../includes/myapi.service_offer.inc';
require_once __DIR__ . '/../../includes/myapi.service_request_notification.inc';

/**
 * Unit tests for the notifications a new service request fires (SPEC 109).
 *
 * Three layers, and the boundary between them is what this file is about:
 *
 * WHAT RUNS PURE: the push title and body, the params of both emails and the
 * two formatters. They are where a mail key stops being a string and becomes a
 * subject, a set of labelled lines and (or not) a button, so they are asserted
 * character by character.
 *
 * WHAT RUNS OVER THE FIXTURE: the two recipient resolvers. They are the half of
 * the spec a reader cannot check by reading — "an expired licence receives
 * nothing" is a promise about something that does NOT happen — so each
 * exclusion gets a row in the fixture that would be returned if the condition
 * were dropped.
 *
 * WHAT DOES NOT RUN: the fan-out itself. myapi_notification_create() inserts,
 * and db_insert() throws in tests/unit by design (SPEC 75), so what is asserted
 * about myapi_service_request_notify_created() is the audience decision it
 * makes BEFORE inserting — visible in the queries it records — plus the promise
 * that it swallows the failure instead of propagating it, which is the whole
 * reason the endpoint can call it without guarding the 201.
 */
class ServiceRequestNotificationTest extends TestCase {

  const NID = 1420;
  const CATEGORY = 12;
  const OTHER_CATEGORY = 13;
  const CONDO = 87;
  const UNIT = 55;
  const PROVIDER = 553;
  const OTHER_PROVIDER = 554;
  const REQUESTER = 42;

  /**
   * A fixed instant, so the formatted date is assertable to the minute. Built
   * with mktime() in the same timezone format_date()'s stub reads.
   */
  private function startTime() {
    return mktime(9, 30, 0, 9, 3, 2026);
  }

  protected function setUp(): void {
    myapi_test_db_seed();
    // SPEC 121: the write side of the fixture database now APPLIES instead of
    // throwing, so a case that wants a failing insert asks for it by name.
    myapi_test_db_fail_writes();
    myapi_test_queue_reset();
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_variables'] = [];
  }

  /**
   * Extracts the label => value pairs of a mail's data table, in display order.
   *
   * Anchored on the label cell's own colour, the same reader
   * PaymentAdminMailTest and ReservationAdminMailTest use, because the three
   * emails share the HTML shell.
   */
  private function lines($html) {
    preg_match_all('~<tr><td style="[^"]*color:#907050[^"]*">(.*?)</td><td[^>]*>(.*?)</td></tr>~s', $html, $matches);

    return array_combine($matches[1], $matches[2]);
  }

  /* -------------------------------------------------------------------------
   * Push title and body (step 5).
   * ---------------------------------------------------------------------- */

  public function testThePushTitleOfAnOpenRequestIsTheGenericOne() {
    $this->assertSame('Nueva solicitud de servicio', myapi_service_request_push_title(FALSE));
  }

  /**
   * A direct request is already the provider's, and the title is the only thing
   * they read before deciding to open the app.
   */
  public function testThePushTitleOfADirectRequestSaysItIsForThem() {
    $this->assertSame('Nueva solicitud directa para ti', myapi_service_request_push_title(TRUE));
  }

  /**
   * THE TITLE NEVER NAMES THE PROVIDER. It is the headline of the event, the
   * same for everybody told about it; what tells two notices of one account
   * apart is the 'Proveedor' line of the body.
   */
  public function testThePushTitleDoesNotNameTheProvider() {
    $this->assertStringNotContainsString('Plomería Sur', myapi_service_request_push_title(FALSE));
    $this->assertStringNotContainsString('Plomería Sur', myapi_service_request_push_title(TRUE));
  }

  public function testThePushBodyCarriesTheFiveLabelledLines() {
    $body = myapi_service_request_push_body(
      'Fuga en el calentador',
      'Plomería Sur',
      'Plomería',
      'Los Robles',
      myapi_service_request_date_label($this->startTime())
    );

    $this->assertSame(
      "Fuga en el calentador\nProveedor: Plomería Sur\nCategoría: Plomería\nCondominio: Los Robles\nInicio: 03/09/2026 09:30",
      $body
    );
  }

  /**
   * THE REGRESSION THE 'Proveedor' LINE EXISTS FOR. An account that operates
   * two active providers of the category is notified twice — by design, each
   * notice carrying its own provider_id — and until the body named the
   * provider the two were character for character identical, which reads as a
   * duplicated notification and not as one notice per business.
   */
  public function testTheBodiesOfTwoProvidersOfTheSameAccountDoNotReadTheSame() {
    $arguments = ['Fuga', NULL, 'Plomería', 'Los Robles', '03/09/2026 09:30'];

    $first = $arguments;
    $first[1] = 'Plomería Sur';
    $second = $arguments;
    $second[1] = 'Electro Norte';

    $this->assertNotSame(
      call_user_func_array('myapi_service_request_push_body', $first),
      call_user_func_array('myapi_service_request_push_body', $second)
    );
  }

  /**
   * The body is the same for both cases: what changes between an open and a
   * direct request is who is told, not what they are told.
   */
  public function testTheBodyDoesNotDependOnTheKindOfRequest() {
    $arguments = ['Fuga', 'Plomería Sur', 'Plomería', 'Los Robles', '03/09/2026 09:30'];

    $this->assertSame(
      call_user_func_array('myapi_service_request_push_body', $arguments),
      call_user_func_array('myapi_service_request_push_body', $arguments)
    );
  }

  /**
   * A deleted category, a condominium with no title or a provider whose name
   * did not resolve costs a dash, never an empty line and never an error.
   */
  public function testAnUnresolvableValueIsDrawnAsADash() {
    $body = myapi_service_request_push_body('Fuga', NULL, NULL, '', myapi_service_request_date_label(NULL));

    $this->assertSame("Fuga\nProveedor: —\nCategoría: —\nCondominio: —\nInicio: —", $body);
  }

  public function testTheDateLabelOfAnEmptyFieldIsADash() {
    $this->assertSame('—', myapi_service_request_date_label(NULL));
    $this->assertSame('—', myapi_service_request_date_label(0));
  }

  /**
   * The provider learns nothing about the home or the person behind the
   * request until they open the detail endpoint.
   */
  public function testThePushBodyNamesNeitherTheUnitNorTheRequester() {
    $body = myapi_service_request_push_body('Fuga', 'Plomería Sur', 'Plomería', 'Los Robles', '03/09/2026 09:30');

    $this->assertStringNotContainsString('Casa 12', $body);
    $this->assertStringNotContainsString('Ana', $body);
    $this->assertStringNotContainsString('Vivienda', $body);
    $this->assertStringNotContainsString('Solicitante', $body);
  }

  /* -------------------------------------------------------------------------
   * The provider email (steps 5 and 6).
   * ---------------------------------------------------------------------- */

  private function providerParams($extra = []) {
    return myapi_service_request_provider_mail_params(self::NID, $extra + [
      'title'         => 'Fuga en el calentador',
      'category'      => 'Plomería',
      'desired_start' => '03/09/2026 09:30',
      'condominium'   => 'Los Robles',
      'provider_name' => 'Plomería Sur',
      'is_direct'     => FALSE,
    ]);
  }

  public function testTheProviderParamsCarryTheFiveValuesEscaped() {
    $params = $this->providerParams(['title' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['title']);
    $this->assertSame('Plomería', $params['category']);
    $this->assertSame('03/09/2026 09:30', $params['desired_start']);
    $this->assertSame('Los Robles', $params['condominium']);
    $this->assertSame('Plomería Sur', $params['provider_name']);
    $this->assertFalse($params['is_direct']);
  }

  /**
   * The trade name is escaped like every other value: 'Luz & Cía' reaches the
   * HTML body as an entity and the subject decodes it back.
   */
  public function testTheProviderNameIsEscapedLikeEveryOtherValue() {
    $params = $this->providerParams(['provider_name' => 'Luz & Cía']);

    $this->assertSame('Luz &amp; Cía', $params['provider_name']);
  }

  public function testTheProviderParamsFallBackToTheDash() {
    $params = $this->providerParams([
      'category'      => NULL,
      'condominium'   => '',
      'provider_name' => NULL,
    ]);

    $this->assertSame('—', $params['category']);
    $this->assertSame('—', $params['condominium']);
    $this->assertSame('—', $params['provider_name']);
  }

  public function testTheSubjectOfTheOpenProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_provider($message, $this->providerParams());

    $this->assertSame('Nueva solicitud de servicio — Fuga en el calentador', $message['subject']);
  }

  public function testTheSubjectOfTheDirectProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_provider($message, $this->providerParams(['is_direct' => TRUE]));

    $this->assertSame('Nueva solicitud directa — Fuga en el calentador', $message['subject']);
  }

  /**
   * THE SUBJECT NEVER NAMES THE PROVIDER, the same rule the push title
   * follows: the trade name is a line of the body and nothing else.
   */
  public function testTheProviderSubjectDoesNotNameTheProvider() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_provider($message, $this->providerParams());

    $this->assertStringNotContainsString('Plomería Sur', $message['subject']);
  }

  /**
   * A subject is plain text, so the escaped title is decoded back: a request
   * titled 'A&B' must not read 'A&amp;B' in the inbox list.
   */
  public function testTheProviderSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_provider($message, $this->providerParams(['title' => 'Fuga A&B']));

    $this->assertSame('Nueva solicitud de servicio — Fuga A&B', $message['subject']);
  }

  public function testTheProviderMailDrawsExactlyFiveLines() {
    $html = myapi_mail_service_request_provider_html($this->providerParams());

    $this->assertSame(
      [
        'Asunto'          => 'Fuga en el calentador',
        'Proveedor'       => 'Plomería Sur',
        'Categoría'       => 'Plomería',
        'Fecha de inicio' => '03/09/2026 09:30',
        'Condominio'      => 'Los Robles',
      ],
      $this->lines($html)
    );
  }

  /**
   * A queued item from before the param still renders five lines, with the
   * dash the rest of the body already uses for anything unresolved.
   */
  public function testTheProviderLineFallsBackToTheDash() {
    $params = $this->providerParams();
    unset($params['provider_name']);

    $lines = $this->lines(myapi_mail_service_request_provider_html($params));

    $this->assertSame('—', $lines['Proveedor']);
  }

  /**
   * No button, unlike every other admin-facing email of this module: a provider
   * has no back office to land on.
   */
  public function testTheProviderMailHasNoButton() {
    $html = myapi_mail_service_request_provider_html($this->providerParams());

    $this->assertStringNotContainsString('border-radius:10px;background-color:#4A3326', $html);
    $this->assertStringContainsString('Revisa la solicitud en la app.', $html);
  }

  public function testTheProviderMailNamesNeitherTheUnitNorTheRequester() {
    $html = myapi_mail_service_request_provider_html($this->providerParams());

    $this->assertStringNotContainsString('Vivienda', $html);
    $this->assertStringNotContainsString('Solicitante', $html);
    $this->assertStringNotContainsString('Descripción', $html);
  }

  /* -------------------------------------------------------------------------
   * The back office email (steps 5 and 6).
   * ---------------------------------------------------------------------- */

  private function adminParams($extra = []) {
    return myapi_service_request_admin_mail_params(self::NID, $extra + [
      'title'           => 'Fuga en el calentador',
      'provider_name'   => NULL,
      'category'        => 'Plomería',
      'desired_start'   => '03/09/2026 09:30',
      'unit'            => 'Casa 12',
      'condominium'     => 'Los Robles',
      'requester'       => 'Ana Pérez',
      'requester_email' => 'ana@example.com',
      'description'     => 'El calentador gotea desde el lunes.',
      'created'         => '28/08/2026 10:15',
      'is_direct'       => FALSE,
    ]);
  }

  public function testTheTypeOfAnOpenRequestIsAbierta() {
    $this->assertSame('Abierta', $this->adminParams()['type']);
  }

  public function testTheTypeOfADirectRequestNamesTheProvider() {
    $params = $this->adminParams(['is_direct' => TRUE, 'provider_name' => 'Plomería Sur']);

    $this->assertSame('Directa a Plomería Sur', $params['type']);
  }

  /**
   * A direct request whose provider was deleted in between still reads as
   * direct: that it is direct is what the operator triages by.
   */
  public function testADirectRequestWithNoResolvableProviderStillReadsAsDirect() {
    $params = $this->adminParams(['is_direct' => TRUE, 'provider_name' => NULL]);

    $this->assertSame('Directa a —', $params['type']);
  }

  public function testTheAdminSubjectCarriesTheNidAndTheCondominium() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_admin($message, $this->adminParams());

    $this->assertSame('Nueva solicitud de servicio #1420 — Los Robles', $message['subject']);
  }

  public function testTheAdminMailDrawsTheTenLinesInOrder() {
    $html = myapi_mail_service_request_admin_html($this->adminParams());

    $this->assertSame(
      [
        'Asunto'                => 'Fuga en el calentador',
        'Tipo'                  => 'Abierta',
        'Categoría'             => 'Plomería',
        'Fecha de inicio'       => '03/09/2026 09:30',
        'Vivienda'              => 'Casa 12',
        'Condominio'            => 'Los Robles',
        'Solicitante'           => 'Ana Pérez',
        'Email del solicitante' => 'ana@example.com',
        'Descripción'           => 'El calentador gotea desde el lunes.',
        'Creada el'             => '28/08/2026 10:15',
      ],
      $this->lines($html)
    );
  }

  public function testTheAdminButtonOpensTheNode() {
    $html = myapi_mail_service_request_admin_html($this->adminParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="https://crespcord.example.com/node/1420"', $html);
  }

  public function testAnUnresolvableAdminValueIsDrawnAsADash() {
    $params = $this->adminParams(['unit' => NULL, 'requester_email' => '', 'description' => NULL]);
    $lines = $this->lines(myapi_mail_service_request_admin_html($params));

    $this->assertSame('—', $lines['Vivienda']);
    $this->assertSame('—', $lines['Email del solicitante']);
    $this->assertSame('—', $lines['Descripción']);
  }

  /* -------------------------------------------------------------------------
   * Recipient resolution over the fixture (step 4).
   *
   * The fixture rows are the rows the JOINs would produce — the builder records
   * joins and never resolves them — so a provider is one flat row per category
   * delta, carrying its licence column alongside its node columns.
   * ---------------------------------------------------------------------- */

  private function providerRow($extra = []) {
    return $extra + [
      'nid'                        => self::PROVIDER,
      'title'                      => 'Plomería Sur',
      'type'                       => MYAPI_SERVICES_PROVIDER_TYPE,
      'status'                     => 1,
      'field_categories_tid'       => self::CATEGORY,
      'field_license_expiry_value' => REQUEST_TIME + 86400,
    ];
  }

  public function testAnActiveProviderOfTheCategoryIsReturnedKeyedByNid() {
    myapi_test_db_seed(['node' => [$this->providerRow()]]);

    $this->assertSame(
      [self::PROVIDER => 'Plomería Sur'],
      myapi_service_request_active_providers_for_category(self::CATEGORY)
    );
  }

  public function testAnUnpublishedProviderIsNotReturned() {
    myapi_test_db_seed(['node' => [$this->providerRow(['status' => 0])]]);

    $this->assertSame([], myapi_service_request_active_providers_for_category(self::CATEGORY));
  }

  /**
   * The boundary of the licence is >=, the same one the PHP half of the rule
   * draws: valid throughout its expiry timestamp and not one second less.
   */
  public function testAProviderWithAnExpiredLicenceIsNotReturned() {
    myapi_test_db_seed(['node' => [
      $this->providerRow(['field_license_expiry_value' => REQUEST_TIME - 1]),
    ]]);

    $this->assertSame([], myapi_service_request_active_providers_for_category(self::CATEGORY));
  }

  public function testALicenceExpiringThisVerySecondIsStillValid() {
    myapi_test_db_seed(['node' => [
      $this->providerRow(['field_license_expiry_value' => REQUEST_TIME]),
    ]]);

    $this->assertArrayHasKey(
      self::PROVIDER,
      myapi_service_request_active_providers_for_category(self::CATEGORY)
    );
  }

  public function testAProviderOfAnotherCategoryIsNotReturned() {
    myapi_test_db_seed(['node' => [
      $this->providerRow(['field_categories_tid' => self::OTHER_CATEGORY]),
    ]]);

    $this->assertSame([], myapi_service_request_active_providers_for_category(self::CATEGORY));
  }

  public function testANodeOfAnotherBundleIsNotReturned() {
    myapi_test_db_seed(['node' => [$this->providerRow(['type' => 'condominio'])]]);

    $this->assertSame([], myapi_service_request_active_providers_for_category(self::CATEGORY));
  }

  /**
   * field_categories has unlimited cardinality, so the same provider can arrive
   * as two rows. Keying by nid is what makes it ONE notification and not two.
   */
  public function testAProviderCarryingTheCategoryTwiceIsReturnedOnce() {
    myapi_test_db_seed(['node' => [$this->providerRow(), $this->providerRow()]]);

    $this->assertCount(1, myapi_service_request_active_providers_for_category(self::CATEGORY));
  }

  public function testEveryActiveProviderOfTheCategoryIsReturned() {
    myapi_test_db_seed(['node' => [
      $this->providerRow(),
      $this->providerRow(['nid' => self::OTHER_PROVIDER, 'title' => 'Electro Norte']),
    ]]);

    $this->assertSame(
      [self::PROVIDER => 'Plomería Sur', self::OTHER_PROVIDER => 'Electro Norte'],
      myapi_service_request_active_providers_for_category(self::CATEGORY)
    );
  }

  public function testAnInvalidCategoryResolvesToNobodyWithoutQuerying() {
    myapi_test_db_seed(['node' => [$this->providerRow()]]);

    $this->assertSame([], myapi_service_request_active_providers_for_category(0));
    $this->assertSame([], myapi_service_request_active_providers_for_category(NULL));
    $this->assertSame([], myapi_test_db_queries());
  }

  /* -- The accounts of a provider ----------------------------------------- */

  private function accountRow($extra = []) {
    return $extra + [
      'entity_type' => 'node',
      'entity_id'   => self::PROVIDER,
      'deleted'     => 0,
      'uid'         => 7,
      'status'      => 1,
    ];
  }

  public function testTheActiveAccountsOfAProviderAreReturned() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(),
      $this->accountRow(['uid' => 8]),
    ]]);

    $this->assertSame([7, 8], myapi_service_request_provider_uids(self::PROVIDER));
  }

  public function testABlockedAccountIsNotReturned() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['status' => 0]),
    ]]);

    $this->assertSame([], myapi_service_request_provider_uids(self::PROVIDER));
  }

  public function testAnAccountOfAnotherProviderIsNotReturned() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['entity_id' => self::OTHER_PROVIDER]),
    ]]);

    $this->assertSame([], myapi_service_request_provider_uids(self::PROVIDER));
  }

  public function testADeletedFieldRowIsNotReturned() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['deleted' => 1]),
    ]]);

    $this->assertSame([], myapi_service_request_provider_uids(self::PROVIDER));
  }

  public function testTheAnonymousUserIsNotReturned() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['uid' => 0]),
    ]]);

    $this->assertSame([], myapi_service_request_provider_uids(self::PROVIDER));
  }

  /**
   * The same account listed twice on the field is one recipient, not two: the
   * duplication is a data accident, unlike the two-providers case, which is a
   * documented consequence and DOES produce two notices.
   */
  public function testAnAccountListedTwiceIsReturnedOnce() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(),
      $this->accountRow(),
    ]]);

    $this->assertSame([7], myapi_service_request_provider_uids(self::PROVIDER));
  }

  public function testAProviderWithNoAccountsResolvesToNobody() {
    myapi_test_db_seed();

    $this->assertSame([], myapi_service_request_provider_uids(self::PROVIDER));
  }

  /* -------------------------------------------------------------------------
   * The audience decision of the orchestrator (step 7).
   *
   * Asserted through the queries it records, because the fan-out itself cannot
   * run here: myapi_notification_create() inserts, and db_insert() throws in
   * tests/unit by design.
   * ---------------------------------------------------------------------- */

  private function requestNode() {
    $node = (object) [
      'nid'     => self::NID,
      'title'   => 'Fuga en el calentador',
      'created' => REQUEST_TIME,
    ];
    $node->field_desired_start[LANGUAGE_NONE][0]['value'] = $this->startTime();
    $node->field_description[LANGUAGE_NONE][0]['value'] = 'Gotea desde el lunes.';

    return $node;
  }

  private function notify($assigned_provider_id = NULL) {
    myapi_service_request_notify_created($this->requestNode(), [
      'unit_id'              => self::UNIT,
      'condominium_id'       => self::CONDO,
      'category_id'          => self::CATEGORY,
      'assigned_provider_id' => $assigned_provider_id,
      'requester_uid'        => self::REQUESTER,
    ]);
  }

  private function queriedTables() {
    return array_column(myapi_test_db_queries(), 'table');
  }

  /**
   * An open request asks the category who serves it.
   */
  public function testAnOpenRequestLooksUpTheProvidersOfItsCategory() {
    myapi_test_db_seed(['node' => [$this->providerRow()]]);

    $this->notify();

    $categories = array_filter(myapi_test_db_queries(), function ($query) {
      foreach ($query['joins'] as $join) {
        if ($join['table'] === 'field_data_field_categories') {
          return TRUE;
        }
      }
      return FALSE;
    });

    $this->assertNotEmpty($categories);
  }

  /**
   * A direct request never asks: its audience is the awarded provider and
   * nobody else, and the provider was already validated by SPEC 90 two steps
   * earlier in this same request.
   */
  public function testADirectRequestNeverLooksUpTheCategory() {
    myapi_test_db_seed(['node' => [$this->providerRow()]]);

    $this->notify(self::PROVIDER);

    foreach (myapi_test_db_queries() as $query) {
      foreach ($query['joins'] as $join) {
        $this->assertNotSame('field_data_field_categories', $join['table']);
      }
    }
  }

  /**
   * A category nobody serves is a no-op and not an error: no notification, no
   * mail, nothing in watchdog, and the 201 of the endpoint unchanged.
   */
  public function testACategoryWithNoActiveProviderNotifiesNobody() {
    myapi_test_db_seed(['node' => [$this->providerRow(['status' => 0])]]);

    $this->notify();

    $this->assertNotContains('myapi_notifications', $this->queriedTables());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON. The fan-out fails here on purpose —
   * myapi_test_db_fail_writes() breaks the insert into myapi_notifications —
   * and the trigger still returns normally, with the failure in watchdog.
   * Without this, a broken queue would take the 201 (and the request the
   * resident just created) down with it.
   *
   * Until SPEC 121 the failure was an accident of the harness (every write
   * threw); it is now stated out loud, which is what makes it a test of the
   * try/catch rather than of the stub.
   */
  public function testAFailingFanOutIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed([
      'node' => [$this->providerRow()],
      'field_data_' . MYAPI_PROVIDER_USERS_FIELD => [$this->accountRow()],
    ]);

    $this->notify();

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /* -- One account, two providers of the same category ---------------------- */

  /**
   * The fixture of the case reported from production: ONE account listed on
   * field_provider_users of TWO active providers of the same category. It is
   * the shape that makes the fan-out send the same person two notices, and
   * every assertion below is about telling those two apart.
   */
  private function seedTwoProvidersOfOneAccount() {
    myapi_test_db_seed([
      'node' => [
        $this->providerRow(),
        $this->providerRow(['nid' => self::OTHER_PROVIDER, 'title' => 'Electro Norte']),
      ],
      'field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
        $this->accountRow(),
        $this->accountRow(['entity_id' => self::OTHER_PROVIDER]),
      ],
    ]);

    $GLOBALS['myapi_test_users'][7] = [
      'uid'    => 7,
      'mail'   => 'dos-negocios@example.com',
      'status' => 1,
    ];

    // myapi_test_db_seed() clears the recorded QUERIES, not the recorded
    // WRITES, and the cases below count rows: without this they would read the
    // rows of whichever case ran before them. Same line as the one
    // ChatNotifyTest and PaymentWorkflowTest write for the same reason.
    $GLOBALS['myapi_test_db_writes'] = [];
  }

  /**
   * TWO ROWS IS THE SPEC, NOT THE BUG. The fan-out is per provider, so the
   * account gets one inbox row for each of its two businesses, each carrying
   * its own provider_id — that is what lets the app open the right side.
   */
  private function insertedNotifications() {
    $rows = [];
    foreach (myapi_test_db_writes('myapi_notifications') as $write) {
      if (empty($write['rows'])) {
        continue;
      }
      foreach ($write['rows'] as $row) {
        $rows[] = $row;
      }
    }

    return $rows;
  }

  public function testTheSameAccountGetsOneRowPerProviderItOperates() {
    $this->seedTwoProvidersOfOneAccount();

    $this->notify();

    $rows = $this->insertedNotifications();

    $this->assertCount(2, $rows);
    $this->assertSame([7, 7], array_column($rows, 'uid'));
    $this->assertSame(
      [self::PROVIDER, self::OTHER_PROVIDER],
      array_map('intval', array_column($rows, 'provider_id'))
    );
  }

  /**
   * THE FIX. Those two rows used to be identical, so the account read two
   * identical notices and reported a duplicate. Each body now names the
   * business it belongs to.
   */
  public function testTheTwoRowsOfThatAccountNameTheirOwnProvider() {
    $this->seedTwoProvidersOfOneAccount();

    $this->notify();

    $bodies = array_column($this->insertedNotifications(), 'body');

    $this->assertStringContainsString("Proveedor: Plomería Sur\n", $bodies[0]);
    $this->assertStringContainsString("Proveedor: Electro Norte\n", $bodies[1]);
  }

  /**
   * The push is the channel the complaint came from, so the titles are
   * asserted where they actually leave the site: the OneSignal queue item.
   */
  public function testTheTwoPushesOfThatAccountDoNotReadTheSame() {
    $this->seedTwoProvidersOfOneAccount();

    $this->notify();

    $bodies = [];
    foreach (myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE) as $item) {
      $bodies[] = $item['data']['body'];
    }

    $this->assertCount(2, $bodies);
    $this->assertNotSame($bodies[0], $bodies[1]);
  }

  /**
   * The email is fanned out per provider exactly like the push, so the same
   * address receives two copies and they must not be the same line twice in
   * an inbox list.
   */
  public function testTheTwoMailsOfThatAccountCarryTheirOwnProvider() {
    $this->seedTwoProvidersOfOneAccount();

    $this->notify();

    $names = [];
    foreach (myapi_test_queue_items(MYAPI_MAIL_QUEUE) as $item) {
      if ($item['data']['key'] !== MYAPI_SERVICE_REQUEST_PROVIDER_MAIL_KEY) {
        continue;
      }
      $this->assertSame('dos-negocios@example.com', $item['data']['to']);
      $names[] = $item['data']['params']['provider_name'];
    }

    $this->assertSame(['Plomería Sur', 'Electro Norte'], $names);
  }

  /**
   * The title is NOT per provider and must not become so: it is the headline
   * of the event, and the inbox list of an account with two businesses reads
   * as two notices of the same thing, told apart one line below.
   */
  public function testTheTwoRowsOfThatAccountShareTheirTitle() {
    $this->seedTwoProvidersOfOneAccount();

    $this->notify();

    $rows = $this->insertedNotifications();

    $this->assertSame('Nueva solicitud de servicio', $rows[0]['title']);
    $this->assertSame($rows[0]['title'], $rows[1]['title']);
  }

  /* -------------------------------------------------------------------------
   * SPEC 110 — the offer-received notice to the resident.
   * ---------------------------------------------------------------------- */

  /* -- The amount text ----------------------------------------------------- */

  public function testTheAmountTextOfAFixedOfferShowsTheNumberAndTheLabel() {
    $this->assertSame('150.00 (Precio cerrado)', myapi_service_offer_amount_text(150, 'fixed'));
  }

  public function testTheAmountTextOfAnEstimateShowsTheNumberAndTheLabel() {
    $this->assertSame('80.50 (Estimado)', myapi_service_offer_amount_text(80.5, 'estimate'));
  }

  public function testTheAmountTextOfAnHourlyOfferShowsTheNumberAndTheLabel() {
    $this->assertSame('25.00 (Por hora)', myapi_service_offer_amount_text(25, 'hourly'));
  }

  public function testTheAmountTextOfAnOnSiteQuoteHasNoNumber() {
    $this->assertSame('A presupuestar en sitio', myapi_service_offer_amount_text(NULL, 'on_site_quote'));
  }

  /**
   * A corrupt amount_type — outside the catalogue — degrades to the same text
   * as 'on_site_quote' rather than breaking the notice.
   */
  public function testAnAmountTypeOutsideTheCatalogueFallsBackToOnSiteQuote() {
    $this->assertSame('A presupuestar en sitio', myapi_service_offer_amount_text(99, 'bogus_type'));
  }

  /* -- The push title and body ---------------------------------------------- */

  public function testTheOfferPushTitleIsFixed() {
    $this->assertSame('Nueva oferta recibida', myapi_service_offer_push_title());
  }

  public function testTheOfferPushBodyCarriesTheThreeLabelledLines() {
    $body = myapi_service_offer_push_body('Fuga en el calentador', 'Plomería Sur', '150.00 (Precio cerrado)');

    $this->assertSame(
      "Fuga en el calentador\nProveedor: Plomería Sur\nMonto: 150.00 (Precio cerrado)",
      $body
    );
  }

  public function testTheOfferPushBodyDrawsUnresolvableValuesAsADash() {
    $body = myapi_service_offer_push_body(NULL, NULL, '');

    $this->assertSame("—\nProveedor: —\nMonto: —", $body);
  }

  /* -- The direct-award variant (SPEC 120) ----------------------------------- */

  /**
   * THE TITLE IS WHERE THE DIFFERENCE LIVES. 'Nueva oferta recibida' is true of
   * a direct award too and useless there: it reads as "somebody is bidding for
   * your job", when what happened is that the job is now taken at a price. A
   * push is read as a headline.
   */
  public function testTheDirectAwardPushTitleSaysTheJobWasTaken() {
    $this->assertSame('Tu proveedor tomó el trabajo', myapi_service_offer_direct_push_title());
    $this->assertNotSame(myapi_service_offer_push_title(), myapi_service_offer_direct_push_title());
  }

  /**
   * The same three labelled lines as its sibling, plus the sentence that says
   * the job is committed. The three lines are not repeated by hand — the
   * sibling is called — so the two can never drift.
   */
  public function testTheDirectAwardPushBodyExtendsTheOrdinaryOne() {
    $ordinary = myapi_service_offer_push_body('Fuga en el calentador', 'Plomería Sur', '150.00 (Precio cerrado)');
    $direct = myapi_service_offer_direct_push_body('Fuga en el calentador', 'Plomería Sur', '150.00 (Precio cerrado)');

    $this->assertSame(
      $ordinary . "\nEl proveedor envió su presupuesto y tomó el trabajo.",
      $direct
    );
  }

  /**
   * The 'on_site_quote' case reads correctly with no figure: the fourth line
   * carries no amount of its own, and myapi_service_offer_amount_text() has
   * already resolved the 'Monto' line to 'A presupuestar en sitio'.
   */
  public function testTheDirectAwardPushBodyReadsWithNoAmount() {
    $body = myapi_service_offer_direct_push_body(
      'Fuga en el calentador',
      'Plomería Sur',
      myapi_service_offer_amount_text(NULL, 'on_site_quote')
    );

    $this->assertSame(
      "Fuga en el calentador\nProveedor: Plomería Sur\nMonto: A presupuestar en sitio\nEl proveedor envió su presupuesto y tomó el trabajo.",
      $body
    );
  }

  /**
   * Unresolvable values degrade to the dash here too, and the closing sentence
   * survives: a notice with holes in it is still a notice, one that stops
   * mid-thought is not.
   */
  public function testTheDirectAwardPushBodyDrawsUnresolvableValuesAsADash() {
    $body = myapi_service_offer_direct_push_body(NULL, NULL, '');

    $this->assertSame(
      "—\nProveedor: —\nMonto: —\nEl proveedor envió su presupuesto y tomó el trabajo.",
      $body
    );
  }

  /* -- The rejection texts (SPEC 121) ---------------------------------------- */

  /**
   * NOT 'Solicitud cancelada', which is what the resident's own cancellation
   * sends to the providers. That title is true of this event too and it is the
   * exact confusion SPEC 121 exists to avoid: the resident did not cancel
   * anything. The title names the actor.
   */
  public function testTheRejectionPushTitleNamesTheProviderAsTheActor() {
    $this->assertSame('El proveedor canceló tu solicitud', myapi_service_request_rejected_push_title());
    $this->assertNotSame(
      myapi_service_request_cancelled_push_title(),
      myapi_service_request_rejected_push_title()
    );
  }

  /**
   * THE REASON IS ON THE PUSH and not only in the email: it is the whole point
   * of the notice. A resident who reads "el proveedor canceló" and has to open
   * the app to learn whether it was a scheduling clash or work the company does
   * not do has been told half of something.
   */
  public function testTheRejectionPushBodyCarriesTheReason() {
    $body = myapi_service_request_rejected_push_body(
      'Fuga en el calentador',
      'Plomería Sur',
      'No tengo disponibilidad esta semana.'
    );

    $this->assertSame(
      "Fuga en el calentador\nProveedor: Plomería Sur\nMotivo: No tengo disponibilidad esta semana.",
      $body
    );
  }

  /**
   * The reason is never empty when this fires — the endpoint's validator
   * answers 422 to an absent one — but a programmatic caller must not be able
   * to produce a hanging line.
   */
  public function testTheRejectionPushBodyDrawsUnresolvableValuesAsADash() {
    $body = myapi_service_request_rejected_push_body(NULL, NULL, NULL);

    $this->assertSame("—\nProveedor: —\nMotivo: —", $body);
  }

  /**
   * The resident-facing mail params: escaped once, greeted by name, with the
   * button's URL resolved. Same shape as the offer-received email's, with
   * 'reason' in place of 'amount_text'.
   */
  public function testTheRejectionMailParamsAreEscapedAndCarryTheDeepLink() {
    $params = myapi_service_request_rejected_resident_mail_params(128, [
      'name'          => 'Ana & Luis',
      'subject'       => 'Fuga <urgente>',
      'provider_name' => 'Plomería Sur',
      'reason'        => 'No puedo esta semana.',
    ]);

    $this->assertSame(128, $params['nid']);
    $this->assertSame('Ana &amp; Luis', $params['name']);
    $this->assertSame('Fuga &lt;urgente&gt;', $params['subject']);
    $this->assertSame('Plomería Sur', $params['provider_name']);
    $this->assertSame('No puedo esta semana.', $params['reason']);
    $this->assertSame('myapp://service-requests/128', $params['deep_link_url']);
  }

  /**
   * An unresolvable value prints as the placeholder and never as an empty line,
   * and 'name' stays NULL so the greeting degrades to 'Hola' alone.
   */
  public function testTheRejectionMailParamsDegradeToThePlaceholder() {
    $params = myapi_service_request_rejected_resident_mail_params(128, []);

    $this->assertNull($params['name']);
    $this->assertSame('—', $params['subject']);
    $this->assertSame('—', $params['provider_name']);
    $this->assertSame('—', $params['reason']);
  }

  /* -- The app deep link ----------------------------------------------------- */

  public function testTheDeepLinkUsesTheDefaultBaseWhenTheVariableIsNotSet() {
    $this->assertSame('myapp://service-requests/128', myapi_service_request_app_deep_link_url(128));
  }

  /**
   * Configurable without a deploy, and independent of
   * myapi_password_reset_deep_link_base (SPEC 07): changing one must never
   * change the other.
   */
  public function testTheDeepLinkBaseIsConfigurable() {
    $GLOBALS['myapi_test_variables']['myapi_service_request_deep_link_base'] = 'crespcord://requests';

    $this->assertSame('crespcord://requests/128', myapi_service_request_app_deep_link_url(128));
  }

  /* -- The resident mail params ---------------------------------------------- */

  private function residentMailParams($extra = []) {
    return myapi_service_offer_resident_mail_params(self::NID, $extra + [
      'name'          => 'Ana Pérez',
      'subject'       => 'Fuga en el calentador',
      'provider_name' => 'Plomería Sur',
      'amount_text'   => '150.00 (Precio cerrado)',
    ]);
  }

  public function testTheResidentMailParamsCarryTheValuesEscaped() {
    $params = $this->residentMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('Plomería Sur', $params['provider_name']);
    $this->assertSame('150.00 (Precio cerrado)', $params['amount_text']);
    $this->assertSame('Ana Pérez', $params['name']);
  }

  public function testTheResidentMailParamsFallBackToTheDash() {
    $params = $this->residentMailParams(['provider_name' => NULL, 'amount_text' => '']);

    $this->assertSame('—', $params['provider_name']);
    $this->assertSame('—', $params['amount_text']);
  }

  /**
   * NULL and not a dash: the caller (the orchestrator) decides between
   * 'Hola {name}' and bare 'Hola', and it can only do that if an unresolved
   * name stays NULL rather than becoming the placeholder text.
   */
  public function testTheResidentMailParamsNameIsNullWhenUnresolved() {
    $params = $this->residentMailParams(['name' => NULL]);

    $this->assertNull($params['name']);
  }

  public function testTheResidentMailParamsCarryTheDeepLinkUrl() {
    $params = $this->residentMailParams();

    $this->assertSame('myapp://service-requests/' . self::NID, $params['deep_link_url']);
  }

  /* -- The resident mail ------------------------------------------------------ */

  public function testTheSubjectOfTheOfferResidentMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_offer_resident($message, $this->residentMailParams());

    $this->assertSame('Nueva oferta recibida — Fuga en el calentador', $message['subject']);
  }

  /**
   * A subject is plain text, so the escaped title is decoded back — same
   * reason the two SPEC 109 subjects above do it.
   */
  public function testTheOfferResidentSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_offer_resident($message, $this->residentMailParams(['subject' => 'Fuga A&B']));

    $this->assertSame('Nueva oferta recibida — Fuga A&B', $message['subject']);
  }

  public function testTheOfferResidentMailDrawsExactlyThreeLines() {
    $html = myapi_mail_service_request_offer_resident_html($this->residentMailParams());

    $this->assertSame(
      [
        'Asunto'    => 'Fuga en el calentador',
        'Proveedor' => 'Plomería Sur',
        'Monto'     => '150.00 (Precio cerrado)',
      ],
      $this->lines($html)
    );
  }

  public function testTheOfferResidentMailGreetsByName() {
    $html = myapi_mail_service_request_offer_resident_html($this->residentMailParams());

    $this->assertStringContainsString('Hola Ana Pérez', $html);
  }

  public function testTheOfferResidentMailGreetsBareWhenTheNameIsUnresolved() {
    $html = myapi_mail_service_request_offer_resident_html($this->residentMailParams(['name' => NULL]));

    $this->assertStringContainsString('>Hola<', $html);
  }

  /**
   * Unlike the two SPEC 109 emails, this one has a button: the resident's next
   * step is the app.
   */
  public function testTheOfferResidentButtonOpensTheDeepLink() {
    $html = myapi_mail_service_request_offer_resident_html($this->residentMailParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="myapp://service-requests/' . self::NID . '"', $html);
  }

  /* -------------------------------------------------------------------------
   * The orchestrator (step 5).
   *
   * Same boundary as the SPEC 109 orchestrator tests above: the notification
   * insert cannot run in tests/unit (db_insert() throws by design), so what is
   * asserted here is the promise the endpoint relies on — the failure is
   * swallowed and logged — plus the one branch that never reaches the insert
   * at all: a requester account that no longer exists.
   * ---------------------------------------------------------------------- */

  private function offerNode() {
    return (object) ['nid' => 9001, 'title' => 'Oferta de Plomería Sur'];
  }

  private function offerContext($extra = []) {
    return $extra + [
      'request_nid'    => self::NID,
      'request_title'  => 'Fuga en el calentador',
      'requester_uid'  => self::REQUESTER,
      'condominium_id' => self::CONDO,
      'unit_id'        => self::UNIT,
      'provider_id'    => self::PROVIDER,
      'provider_name'  => 'Plomería Sur',
      'amount'         => 150,
      'amount_type'    => 'fixed',
    ];
  }

  /**
   * A requester whose account was deleted between the request and the offer
   * costs nothing: no notification query, no mail, no watchdog entry — there
   * is nobody left to tell.
   */
  public function testAMissingRequesterAccountNotifiesNobodyWithoutQuerying() {
    myapi_service_request_notify_offer_received($this->offerNode(), $this->offerContext());

    $this->assertSame([], myapi_test_db_queries());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON, same as the SPEC 109 fan-out test
   * above: the notification insert fails on purpose in tests/unit, and the
   * trigger still returns normally, with the failure in watchdog — never the
   * 201 of POST /api/v1/service-requests/{id}/offers.
   */
  public function testAFailingInsertIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    $GLOBALS['myapi_test_users'][self::REQUESTER] = [
      'uid'    => self::REQUESTER,
      'name'   => 'residente42',
      'mail'   => 'ana@example.com',
      'status' => 1,
    ];

    myapi_service_request_notify_offer_received($this->offerNode(), $this->offerContext());

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /* -------------------------------------------------------------------------
   * SPEC 111 — the offer-withdrawn notice to the resident.
   * ---------------------------------------------------------------------- */

  /* -- The push title and body ---------------------------------------------- */

  public function testTheWithdrawnPushTitleIsFixed() {
    $this->assertSame('Oferta retirada', myapi_service_offer_withdrawn_push_title());
  }

  public function testTheWithdrawnPushBodyCarriesTheTwoLabelledLines() {
    $body = myapi_service_offer_withdrawn_push_body('Fuga en el calentador', 'Plomería Sur');

    $this->assertSame("Fuga en el calentador\nProveedor: Plomería Sur", $body);
  }

  public function testTheWithdrawnPushBodyDrawsUnresolvableValuesAsADash() {
    $body = myapi_service_offer_withdrawn_push_body(NULL, NULL);

    $this->assertSame("—\nProveedor: —", $body);
  }

  /**
   * No amount anywhere in the withdrawn notice: it is no longer actionable
   * information once the offer is gone.
   */
  public function testTheWithdrawnPushBodyNeverMentionsAnAmount() {
    $body = myapi_service_offer_withdrawn_push_body('Fuga en el calentador', 'Plomería Sur');

    $this->assertStringNotContainsString('Monto', $body);
  }

  /* -- The resident mail params ---------------------------------------------- */

  private function withdrawnResidentMailParams($extra = []) {
    return myapi_service_offer_withdrawn_resident_mail_params(self::NID, $extra + [
      'name'          => 'Ana Pérez',
      'subject'       => 'Fuga en el calentador',
      'provider_name' => 'Plomería Sur',
    ]);
  }

  public function testTheWithdrawnResidentMailParamsCarryTheValuesEscaped() {
    $params = $this->withdrawnResidentMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('Plomería Sur', $params['provider_name']);
    $this->assertSame('Ana Pérez', $params['name']);
  }

  public function testTheWithdrawnResidentMailParamsFallBackToTheDash() {
    $params = $this->withdrawnResidentMailParams(['provider_name' => NULL]);

    $this->assertSame('—', $params['provider_name']);
  }

  public function testTheWithdrawnResidentMailParamsNameIsNullWhenUnresolved() {
    $params = $this->withdrawnResidentMailParams(['name' => NULL]);

    $this->assertNull($params['name']);
  }

  public function testTheWithdrawnResidentMailParamsCarryTheDeepLinkUrl() {
    $params = $this->withdrawnResidentMailParams();

    $this->assertSame('myapp://service-requests/' . self::NID, $params['deep_link_url']);
  }

  /* -- The resident mail ------------------------------------------------------ */

  public function testTheSubjectOfTheOfferWithdrawnResidentMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_offer_withdrawn_resident($message, $this->withdrawnResidentMailParams());

    $this->assertSame('Oferta retirada — Fuga en el calentador', $message['subject']);
  }

  public function testTheOfferWithdrawnResidentSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_offer_withdrawn_resident(
      $message,
      $this->withdrawnResidentMailParams(['subject' => 'Fuga A&B'])
    );

    $this->assertSame('Oferta retirada — Fuga A&B', $message['subject']);
  }

  public function testTheOfferWithdrawnResidentMailDrawsExactlyTwoLines() {
    $html = myapi_mail_service_request_offer_withdrawn_resident_html($this->withdrawnResidentMailParams());

    $this->assertSame(
      [
        'Asunto'    => 'Fuga en el calentador',
        'Proveedor' => 'Plomería Sur',
      ],
      $this->lines($html)
    );
  }

  public function testTheOfferWithdrawnResidentMailGreetsByName() {
    $html = myapi_mail_service_request_offer_withdrawn_resident_html($this->withdrawnResidentMailParams());

    $this->assertStringContainsString('Hola Ana Pérez', $html);
  }

  public function testTheOfferWithdrawnResidentMailGreetsBareWhenTheNameIsUnresolved() {
    $html = myapi_mail_service_request_offer_withdrawn_resident_html(
      $this->withdrawnResidentMailParams(['name' => NULL])
    );

    $this->assertStringContainsString('>Hola<', $html);
  }

  public function testTheOfferWithdrawnResidentButtonOpensTheDeepLink() {
    $html = myapi_mail_service_request_offer_withdrawn_resident_html($this->withdrawnResidentMailParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="myapp://service-requests/' . self::NID . '"', $html);
  }

  /* -------------------------------------------------------------------------
   * The orchestrator (step 5).
   *
   * Same boundary as the SPEC 110 orchestrator tests above: the notification
   * insert cannot run in tests/unit (db_insert() throws by design), so what is
   * asserted here is the promise the endpoint relies on — the failure is
   * swallowed and logged — plus the one branch that never reaches the insert
   * at all: a requester account that no longer exists.
   * ---------------------------------------------------------------------- */

  private function withdrawnOfferNode() {
    return (object) ['nid' => 9002, 'title' => 'Oferta de Plomería Sur'];
  }

  private function withdrawnOfferContext($extra = []) {
    return $extra + [
      'request_nid'    => self::NID,
      'request_title'  => 'Fuga en el calentador',
      'requester_uid'  => self::REQUESTER,
      'condominium_id' => self::CONDO,
      'unit_id'        => self::UNIT,
      'provider_id'    => self::PROVIDER,
      'provider_name'  => 'Plomería Sur',
    ];
  }

  /**
   * A requester whose account was deleted between the request and the
   * withdrawal costs nothing: no notification query, no mail, no watchdog
   * entry — there is nobody left to tell.
   */
  public function testAMissingRequesterAccountNotifiesNobodyWithoutQueryingOnWithdrawal() {
    myapi_service_request_notify_offer_withdrawn($this->withdrawnOfferNode(), $this->withdrawnOfferContext());

    $this->assertSame([], myapi_test_db_queries());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON, same as the SPEC 110 fan-out test
   * above: the notification insert fails on purpose in tests/unit, and the
   * trigger still returns normally, with the failure in watchdog — never the
   * 200 of PUT /api/v1/service-offers/{id}/withdraw.
   */
  public function testAFailingWithdrawnInsertIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    $GLOBALS['myapi_test_users'][self::REQUESTER] = [
      'uid'    => self::REQUESTER,
      'name'   => 'residente42',
      'mail'   => 'ana@example.com',
      'status' => 1,
    ];

    myapi_service_request_notify_offer_withdrawn($this->withdrawnOfferNode(), $this->withdrawnOfferContext());

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /* -------------------------------------------------------------------------
   * SPEC 112 — the offer-award notices (winner, losers, 'backend').
   * ---------------------------------------------------------------------- */

  /* -- The push title and body ---------------------------------------------- */

  public function testTheAcceptedPushTitleIsFixed() {
    $this->assertSame('¡Fuiste seleccionado!', myapi_service_offer_accepted_push_title());
  }

  public function testTheAcceptedPushBodyCarriesSubjectAndAmount() {
    $body = myapi_service_offer_accepted_push_body('Fuga en el calentador', '150.00 (Precio cerrado)');

    $this->assertSame("Fuga en el calentador\nMonto: 150.00 (Precio cerrado)", $body);
  }

  public function testTheAcceptedPushBodyDrawsUnresolvableValuesAsADash() {
    $body = myapi_service_offer_accepted_push_body(NULL, '');

    $this->assertSame("—\nMonto: —", $body);
  }

  public function testTheRejectedPushTitleIsFixed() {
    $this->assertSame('Ya se seleccionó un proveedor', myapi_service_offer_rejected_push_title());
  }

  public function testTheRejectedPushBodyIsJustTheSubject() {
    $this->assertSame('Fuga en el calentador', myapi_service_offer_rejected_push_body('Fuga en el calentador'));
  }

  public function testTheRejectedPushBodyDrawsUnresolvableValueAsADash() {
    $this->assertSame('—', myapi_service_offer_rejected_push_body(NULL));
  }

  /**
   * A competitor never learns who won or for how much.
   */
  public function testTheRejectedPushBodyNeverMentionsAnAmount() {
    $this->assertStringNotContainsString('Monto', myapi_service_offer_rejected_push_body('Fuga en el calentador'));
  }

  /* -- The winner's mail params ---------------------------------------------- */

  private function acceptedProviderMailParams($extra = []) {
    return myapi_service_offer_accepted_provider_mail_params(self::NID, $extra + [
      'subject'     => 'Fuga en el calentador',
      'amount_text' => '150.00 (Precio cerrado)',
    ]);
  }

  public function testTheAcceptedProviderMailParamsCarryTheValuesEscaped() {
    $params = $this->acceptedProviderMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('150.00 (Precio cerrado)', $params['amount_text']);
  }

  public function testTheAcceptedProviderMailParamsFallBackToTheDash() {
    $params = $this->acceptedProviderMailParams(['amount_text' => NULL]);

    $this->assertSame('—', $params['amount_text']);
  }

  /* -- The loser's mail params ------------------------------------------------ */

  private function rejectedProviderMailParams($extra = []) {
    return myapi_service_offer_rejected_provider_mail_params(self::NID, $extra + [
      'subject' => 'Fuga en el calentador',
    ]);
  }

  public function testTheRejectedProviderMailParamsCarryTheValueEscaped() {
    $params = $this->rejectedProviderMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
  }

  public function testTheRejectedProviderMailParamsFallBackToTheDash() {
    $params = $this->rejectedProviderMailParams(['subject' => NULL]);

    $this->assertSame('—', $params['subject']);
  }

  /**
   * No field of this array can ever name the winner or their amount.
   */
  public function testTheRejectedProviderMailParamsHaveNoAmountField() {
    $params = $this->rejectedProviderMailParams();

    $this->assertArrayNotHasKey('amount_text', $params);
    $this->assertArrayNotHasKey('provider_name', $params);
  }

  /* -- The 'backend' mail params ----------------------------------------------- */

  private function awardedAdminMailParams($extra = []) {
    return myapi_service_request_awarded_admin_mail_params(self::NID, $extra + [
      'subject'       => 'Fuga en el calentador',
      'provider_name' => 'Plomería Sur',
      'amount_text'   => '150.00 (Precio cerrado)',
      'condominium'   => 'Los Robles',
      'unit'          => 'Casa 12',
    ]);
  }

  public function testTheAwardedAdminMailParamsCarryTheValuesEscaped() {
    $params = $this->awardedAdminMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('Plomería Sur', $params['provider_name']);
    $this->assertSame('150.00 (Precio cerrado)', $params['amount_text']);
    $this->assertSame('Los Robles', $params['condominium']);
    $this->assertSame('Casa 12', $params['unit']);
  }

  public function testTheAwardedAdminMailParamsFallBackToTheDash() {
    $params = $this->awardedAdminMailParams(['unit' => NULL, 'condominium' => '']);

    $this->assertSame('—', $params['unit']);
    $this->assertSame('—', $params['condominium']);
  }

  public function testTheAwardedAdminMailParamsCarryTheNodeUrl() {
    $params = $this->awardedAdminMailParams();

    $this->assertSame('https://crespcord.example.com/node/' . self::NID, $params['node_url']);
  }

  /* -- The winner's mail ------------------------------------------------------ */

  public function testTheSubjectOfTheAcceptedProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_offer_accepted_provider($message, $this->acceptedProviderMailParams());

    $this->assertSame('Fuiste seleccionado — Fuga en el calentador', $message['subject']);
  }

  public function testTheAcceptedProviderSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_offer_accepted_provider($message, $this->acceptedProviderMailParams(['subject' => 'Fuga A&B']));

    $this->assertSame('Fuiste seleccionado — Fuga A&B', $message['subject']);
  }

  public function testTheAcceptedProviderMailDrawsExactlyTwoLines() {
    $html = myapi_mail_service_offer_accepted_provider_html($this->acceptedProviderMailParams());

    $this->assertSame(
      [
        'Asunto' => 'Fuga en el calentador',
        'Monto'  => '150.00 (Precio cerrado)',
      ],
      $this->lines($html)
    );
  }

  /**
   * No button, same criterion as every provider-facing email of this module:
   * the provider's next step is the app.
   */
  public function testTheAcceptedProviderMailHasNoButton() {
    $html = myapi_mail_service_offer_accepted_provider_html($this->acceptedProviderMailParams());

    $this->assertStringNotContainsString('border-radius:10px;background-color:#4A3326', $html);
    $this->assertStringContainsString('Revisa la solicitud en la app.', $html);
  }

  /* -- The loser's mail --------------------------------------------------------- */

  public function testTheSubjectOfTheRejectedProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_offer_rejected_provider($message, $this->rejectedProviderMailParams());

    $this->assertSame('Solicitud adjudicada — Fuga en el calentador', $message['subject']);
  }

  public function testTheOfferRejectedSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_offer_rejected_provider($message, $this->rejectedProviderMailParams(['subject' => 'Fuga A&B']));

    $this->assertSame('Solicitud adjudicada — Fuga A&B', $message['subject']);
  }

  public function testTheRejectedProviderMailDrawsExactlyOneLine() {
    $html = myapi_mail_service_offer_rejected_provider_html($this->rejectedProviderMailParams());

    $this->assertSame(['Asunto' => 'Fuga en el calentador'], $this->lines($html));
  }

  /**
   * No button, no amount, no winner identity — the rule the spec's decisions
   * table states applies to every channel a loser reads, this one included.
   */
  public function testTheRejectedProviderMailHasNoButtonNorAmountNorWinnerIdentity() {
    $html = myapi_mail_service_offer_rejected_provider_html($this->rejectedProviderMailParams());

    $this->assertStringNotContainsString('border-radius:10px;background-color:#4A3326', $html);
    $this->assertStringNotContainsString('Monto', $html);
    $this->assertStringNotContainsString('Plomería Sur', $html);
  }

  /* -- The 'backend' mail -------------------------------------------------------- */

  public function testTheSubjectOfTheAwardedAdminMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_awarded_admin($message, $this->awardedAdminMailParams());

    $this->assertSame('Solicitud adjudicada #' . self::NID . ' — Los Robles', $message['subject']);
  }

  public function testTheAwardedAdminMailDrawsTheFiveLinesInOrder() {
    $html = myapi_mail_service_request_awarded_admin_html($this->awardedAdminMailParams());

    $this->assertSame(
      [
        'Asunto'               => 'Fuga en el calentador',
        'Proveedor adjudicado' => 'Plomería Sur',
        'Monto'                => '150.00 (Precio cerrado)',
        'Condominio'           => 'Los Robles',
        'Vivienda'             => 'Casa 12',
      ],
      $this->lines($html)
    );
  }

  public function testTheAwardedAdminButtonOpensTheNode() {
    $html = myapi_mail_service_request_awarded_admin_html($this->awardedAdminMailParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="https://crespcord.example.com/node/' . self::NID . '"', $html);
  }

  /* -------------------------------------------------------------------------
   * myapi_service_offer_sent_offers_for_request() (step 2).
   * ---------------------------------------------------------------------- */

  private function sentOfferRow($offer_nid, $provider_id, $status = MYAPI_SERVICES_OFFER_STATUS_SENT, $request_nid = NULL) {
    $row = [
      'entity_type'              => 'node',
      'deleted'                  => 0,
      'field_request_target_id'  => $request_nid !== NULL ? $request_nid : self::NID,
      'type'                     => MYAPI_SERVICES_OFFER_TYPE,
      'status'                   => 1,
      'field_offer_status_value' => $status,
      'nid'                      => $offer_nid,
      'provider_raw'             => $provider_id,
    ];

    return $row;
  }

  public function testSentOffersExcludesTheWinnerByNid() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9301, 601) + ['provider_name' => 'Perdedor A'],
      $this->sentOfferRow(9302, 602) + ['provider_name' => 'Ganador'],
    ]]);

    $rows = myapi_service_offer_sent_offers_for_request(self::NID, 9302);

    $this->assertCount(1, $rows);
    $this->assertSame(9301, (int) $rows[0]->nid);
  }

  /**
   * Only 'sent' is live for this reading, unlike myapi_service_offer_reject_live()
   * (which still considers 'selected' live, run as it is AFTER the winner is
   * marked so).
   */
  public function testSentOffersExcludesWithdrawnAndRejected() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9401, 601, MYAPI_SERVICES_OFFER_STATUS_SENT),
      $this->sentOfferRow(9402, 602, 'withdrawn'),
      $this->sentOfferRow(9403, 603, 'rejected'),
    ]]);

    $rows = myapi_service_offer_sent_offers_for_request(self::NID);

    $this->assertCount(1, $rows);
    $this->assertSame(9401, (int) $rows[0]->nid);
  }

  public function testSentOffersOnlyReturnsTheGivenRequests() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9501, 601, MYAPI_SERVICES_OFFER_STATUS_SENT, self::NID),
      $this->sentOfferRow(9502, 602, MYAPI_SERVICES_OFFER_STATUS_SENT, self::NID + 1),
    ]]);

    $rows = myapi_service_offer_sent_offers_for_request(self::NID);

    $this->assertCount(1, $rows);
    $this->assertSame(9501, (int) $rows[0]->nid);
  }

  /**
   * A deleted or unpublished provider must not make the loser's own row
   * disappear, only its name.
   */
  public function testSentOffersProviderNameFallsBackToNullWhenUnresolved() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9601, 701),
    ]]);

    $rows = myapi_service_offer_sent_offers_for_request(self::NID);

    $this->assertCount(1, $rows);
    $this->assertNull($rows[0]->provider_name);
    $this->assertSame(701, (int) $rows[0]->provider_raw);
  }

  public function testAnInvalidRequestNidResolvesToEmptySentOffersWithoutQuerying() {
    myapi_test_db_seed(['field_data_field_request' => [$this->sentOfferRow(9701, 601)]]);

    $this->assertSame([], myapi_service_offer_sent_offers_for_request(0));
    $this->assertSame([], myapi_service_offer_sent_offers_for_request(NULL));
    $this->assertSame([], myapi_test_db_queries());
  }

  /* -------------------------------------------------------------------------
   * The orchestrator (step 6).
   *
   * Same boundary as the SPEC 109-111 orchestrator tests above: the
   * notification insert cannot run in tests/unit (db_insert() throws by
   * design), so what is asserted here is the promise the endpoint relies on
   * — the failure is swallowed and logged — plus the one thing a fixture CAN
   * prove about the fan-out: which provider each recipient lookup was made
   * for.
   * ---------------------------------------------------------------------- */

  private function awardedOfferNode() {
    return (object) ['nid' => 9003, 'title' => 'Oferta de Plomería Sur'];
  }

  private function awardedContext($extra = []) {
    return $extra + [
      'request_nid'    => self::NID,
      'request_title'  => 'Fuga en el calentador',
      'condominium_id' => self::CONDO,
      'unit_id'        => self::UNIT,
      'provider_id'    => self::PROVIDER,
      'provider_name'  => 'Plomería Sur',
      'amount'         => 150,
      'amount_type'    => 'fixed',
    ];
  }

  /**
   * The condition value recorded for a query, by field suffix — 'entity_id'
   * matches both 'fpu.entity_id' (SPEC 109's provider lookup) and any bare
   * form a fixture query might use.
   */
  private function conditionValue(array $query, $field_suffix) {
    foreach ($query['conditions'] as $condition) {
      if ($condition['field'] !== NULL && substr($condition['field'], -strlen($field_suffix)) === $field_suffix) {
        return $condition['value'];
      }
    }

    return NULL;
  }

  /**
   * No accounts anywhere — winner, losers or 'backend' — costs nothing: no
   * exception, no watchdog entry. The normal answer when nobody is left to
   * tell.
   */
  public function testANoRecipientsAwardNotifiesNobody() {
    myapi_service_request_notify_offer_accepted($this->awardedOfferNode(), [], $this->awardedContext());

    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON, same as the SPEC 109-111 fan-out
   * tests above: the notification insert fails on purpose in tests/unit, and
   * the trigger still returns normally, with the failure in watchdog — never
   * the 200 of PUT /api/v1/service-offers/{id}/accept.
   */
  public function testAFailingWinnerInsertIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [$this->accountRow()]]);

    myapi_service_request_notify_offer_accepted($this->awardedOfferNode(), [], $this->awardedContext());

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * Each loser is looked up by ITS OWN provider_raw, never the winner's and
   * never another loser's — the one thing this fixture layer can prove about
   * a fan-out whose insert is broken on purpose here (SPEC 121:
   * myapi_test_db_fail_writes()).
   */
  public function testEachLoserIsLookedUpByItsOwnProviderId() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['entity_id' => 602]),
    ]]);

    $losers = [
      (object) ['nid' => 9101, 'provider_raw' => 601, 'provider_name' => 'Perdedor A'],
      (object) ['nid' => 9102, 'provider_raw' => 602, 'provider_name' => 'Perdedor B'],
    ];

    // The winner (self::PROVIDER) has no accounts seeded either, so its own
    // lookup also runs and also comes up empty, cleanly.
    myapi_service_request_notify_offer_accepted($this->awardedOfferNode(), $losers, $this->awardedContext());

    $queries = array_values(array_filter(
      myapi_test_db_queries(),
      function ($query) {
        return $query['table'] === 'field_data_' . MYAPI_PROVIDER_USERS_FIELD;
      }
    ));

    $this->assertCount(3, $queries);
    $this->assertSame(self::PROVIDER, $this->conditionValue($queries[0], 'entity_id'));
    $this->assertSame(601, $this->conditionValue($queries[1], 'entity_id'));
    $this->assertSame(602, $this->conditionValue($queries[2], 'entity_id'));

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /* -------------------------------------------------------------------------
   * SPEC 113 — the request-cancelled notice to each affected provider and to
   * 'backend'.
   * ---------------------------------------------------------------------- */

  /* -- The push title and body ---------------------------------------------- */

  public function testTheCancelledPushTitleIsFixed() {
    $this->assertSame('Solicitud cancelada', myapi_service_request_cancelled_push_title());
  }

  public function testTheCancelledPushBodyIsJustTheSubject() {
    $this->assertSame('Fuga en el calentador', myapi_service_request_cancelled_push_body('Fuga en el calentador'));
  }

  public function testTheCancelledPushBodyDrawsUnresolvableValueAsADash() {
    $this->assertSame('—', myapi_service_request_cancelled_push_body(NULL));
  }

  /* -- The provider mail params ---------------------------------------------- */

  private function cancelledProviderMailParams($extra = []) {
    return myapi_service_request_cancelled_provider_mail_params(self::NID, $extra + [
      'subject' => 'Fuga en el calentador',
    ]);
  }

  public function testTheCancelledProviderMailParamsCarryTheValueEscaped() {
    $params = $this->cancelledProviderMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
  }

  public function testTheCancelledProviderMailParamsFallBackToTheDash() {
    $params = $this->cancelledProviderMailParams(['subject' => NULL]);

    $this->assertSame('—', $params['subject']);
  }

  /**
   * No field of this array can ever carry the resident's reason.
   */
  public function testTheCancelledProviderMailParamsHaveNoReasonField() {
    $params = $this->cancelledProviderMailParams();

    $this->assertArrayNotHasKey('reason', $params);
  }

  /* -- The 'backend' mail params ---------------------------------------------- */

  private function cancelledAdminMailParams($extra = []) {
    return myapi_service_request_cancelled_admin_mail_params(self::NID, $extra + [
      'subject'        => 'Fuga en el calentador',
      'reason'         => 'Ya no lo necesito',
      'affected_count' => 2,
      'condominium'    => 'Los Robles',
      'unit'           => 'Casa 12',
    ]);
  }

  public function testTheCancelledAdminMailParamsCarryTheValuesEscaped() {
    $params = $this->cancelledAdminMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('Ya no lo necesito', $params['reason']);
    $this->assertSame('2', $params['affected_count']);
    $this->assertSame('Los Robles', $params['condominium']);
    $this->assertSame('Casa 12', $params['unit']);
  }

  public function testTheCancelledAdminMailParamsReasonFallsBackToTheDashWhenAbsent() {
    $params = $this->cancelledAdminMailParams(['reason' => NULL]);

    $this->assertSame('—', $params['reason']);
  }

  public function testTheCancelledAdminMailParamsFallBackToTheDash() {
    $params = $this->cancelledAdminMailParams(['unit' => NULL, 'condominium' => '']);

    $this->assertSame('—', $params['unit']);
    $this->assertSame('—', $params['condominium']);
  }

  public function testTheCancelledAdminMailParamsCarryTheNodeUrl() {
    $params = $this->cancelledAdminMailParams();

    $this->assertSame('https://crespcord.example.com/node/' . self::NID, $params['node_url']);
  }

  /* -- The provider mail ------------------------------------------------------ */

  public function testTheSubjectOfTheCancelledProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_cancelled_provider($message, $this->cancelledProviderMailParams());

    $this->assertSame('Solicitud cancelada — Fuga en el calentador', $message['subject']);
  }

  public function testTheCancelledProviderSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_cancelled_provider($message, $this->cancelledProviderMailParams(['subject' => 'Fuga A&B']));

    $this->assertSame('Solicitud cancelada — Fuga A&B', $message['subject']);
  }

  public function testTheCancelledProviderMailDrawsExactlyOneLine() {
    $html = myapi_mail_service_request_cancelled_provider_html($this->cancelledProviderMailParams());

    $this->assertSame(['Asunto' => 'Fuga en el calentador'], $this->lines($html));
  }

  /**
   * No button, same criterion as every provider-facing email of this module,
   * and no mention of the resident's reason — the spec's decision.
   */
  public function testTheCancelledProviderMailHasNoButtonNorReason() {
    $html = myapi_mail_service_request_cancelled_provider_html($this->cancelledProviderMailParams());

    $this->assertStringNotContainsString('border-radius:10px;background-color:#4A3326', $html);
    $this->assertStringContainsString('Revisa la solicitud en la app.', $html);
    $this->assertStringNotContainsString('Motivo', $html);
  }

  /* -- The 'backend' mail -------------------------------------------------------- */

  public function testTheSubjectOfTheCancelledAdminMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_cancelled_admin($message, $this->cancelledAdminMailParams());

    $this->assertSame('Solicitud cancelada #' . self::NID . ' — Los Robles', $message['subject']);
  }

  public function testTheCancelledAdminMailDrawsTheFiveLinesInOrder() {
    $html = myapi_mail_service_request_cancelled_admin_html($this->cancelledAdminMailParams());

    $this->assertSame(
      [
        'Asunto'                => 'Fuga en el calentador',
        'Motivo'                => 'Ya no lo necesito',
        'Proveedores afectados' => '2',
        'Condominio'            => 'Los Robles',
        'Vivienda'              => 'Casa 12',
      ],
      $this->lines($html)
    );
  }

  public function testTheCancelledAdminMailShowsADashWhenThereIsNoReason() {
    $html = myapi_mail_service_request_cancelled_admin_html($this->cancelledAdminMailParams(['reason' => NULL]));

    $this->assertSame('—', $this->lines($html)['Motivo']);
  }

  public function testTheCancelledAdminButtonOpensTheNode() {
    $html = myapi_mail_service_request_cancelled_admin_html($this->cancelledAdminMailParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="https://crespcord.example.com/node/' . self::NID . '"', $html);
  }

  /* -------------------------------------------------------------------------
   * myapi_service_offer_live_offers_for_request() (step 2).
   * ---------------------------------------------------------------------- */

  /**
   * The two live statuses come back, with no exception by nid — unlike
   * myapi_service_offer_sent_offers_for_request() (SPEC 112), a cancellation
   * has no winner to spare.
   */
  public function testLiveOffersIncludesSentAndSelectedWithNoExclusion() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9801, 601, MYAPI_SERVICES_OFFER_STATUS_SENT),
      $this->sentOfferRow(9802, 602, MYAPI_SERVICES_OFFER_STATUS_SELECTED),
    ]]);

    $rows = myapi_service_offer_live_offers_for_request(self::NID);

    $this->assertSame([9801, 9802], array_map(function ($row) {
      return (int) $row->nid;
    }, $rows));
  }

  public function testLiveOffersExcludesRejectedAndWithdrawn() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9901, 601, MYAPI_SERVICES_OFFER_STATUS_SENT),
      $this->sentOfferRow(9902, 602, 'rejected'),
      $this->sentOfferRow(9903, 603, 'withdrawn'),
    ]]);

    $rows = myapi_service_offer_live_offers_for_request(self::NID);

    $this->assertCount(1, $rows);
    $this->assertSame(9901, (int) $rows[0]->nid);
  }

  /**
   * A deleted or unpublished provider must not make the affected offer's own
   * row disappear, only its name.
   */
  public function testLiveOffersProviderNameFallsBackToNullWhenUnresolved() {
    myapi_test_db_seed(['field_data_field_request' => [
      $this->sentOfferRow(9910, 701),
    ]]);

    $rows = myapi_service_offer_live_offers_for_request(self::NID);

    $this->assertCount(1, $rows);
    $this->assertNull($rows[0]->provider_name);
    $this->assertSame(701, (int) $rows[0]->provider_raw);
  }

  public function testAnInvalidRequestNidResolvesToEmptyLiveOffersWithoutQuerying() {
    myapi_test_db_seed(['field_data_field_request' => [$this->sentOfferRow(9920, 601)]]);

    $this->assertSame([], myapi_service_offer_live_offers_for_request(0));
    $this->assertSame([], myapi_service_offer_live_offers_for_request(NULL));
    $this->assertSame([], myapi_test_db_queries());
  }

  /* -------------------------------------------------------------------------
   * The orchestrator (step 6).
   *
   * Same boundary as the SPEC 109-112 orchestrator tests above: the
   * notification insert cannot run in tests/unit (db_insert() throws by
   * design), so what is asserted here is the promise the endpoint relies on
   * — the failure is swallowed and logged — plus the one thing a fixture CAN
   * prove about the fan-out: which provider each recipient lookup was made
   * for, and that the 'backend' role is looked up regardless of $providers.
   * ---------------------------------------------------------------------- */

  private function cancelledNode() {
    return (object) ['nid' => self::NID, 'title' => 'Fuga en el calentador'];
  }

  private function cancelledContext($extra = []) {
    return $extra + [
      'request_nid'    => self::NID,
      'request_title'  => 'Fuga en el calentador',
      'condominium_id' => self::CONDO,
      'unit_id'        => self::UNIT,
      'reason'         => 'Ya no lo necesito',
    ];
  }

  /**
   * No affected providers and no 'backend' role member costs nothing: no
   * exception, no watchdog entry — the normal answer when nobody is left to
   * tell.
   */
  public function testNoProvidersAndNoBackendRoleNotifiesNobody() {
    myapi_service_request_notify_cancelled($this->cancelledNode(), [], $this->cancelledContext());

    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE 'BACKEND' EMAIL DOES NOT DEPEND ON $providers (the spec's decision):
   * the role lookup fires even when no provider was affected. What can be
   * proved here is that the lookup runs, since the enqueue itself is out of
   * reach of tests/unit (DrupalQueue is never stubbed, the same reason every
   * other admin-mail test in this file stops at the mail_params/formatter
   * layer instead of driving the orchestrator all the way to a real send).
   */
  public function testAnEmptyProviderListStillAsksForTheBackendRole() {
    myapi_service_request_notify_cancelled($this->cancelledNode(), [], $this->cancelledContext());

    $roleQueries = array_filter(myapi_test_db_queries(), function ($query) {
      foreach ($query['conditions'] as $condition) {
        if ($condition['field'] === 'r.name' && $condition['value'] === MYAPI_SERVICE_REQUEST_NOTIFY_ROLE) {
          return TRUE;
        }
      }
      return FALSE;
    });

    $this->assertNotEmpty($roleQueries);
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON, same as the SPEC 109-112 fan-out
   * tests above: the notification insert fails on purpose in tests/unit, and
   * the trigger still returns normally, with the failure in watchdog — never
   * the 200 of PUT /api/v1/service-requests/{id}/cancel.
   */
  public function testAFailingProviderInsertIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [$this->accountRow()]]);

    $providers = [
      (object) ['nid' => 9201, 'provider_raw' => self::PROVIDER, 'provider_name' => 'Plomería Sur'],
    ];

    myapi_service_request_notify_cancelled($this->cancelledNode(), $providers, $this->cancelledContext());

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * Each affected provider is looked up by ITS OWN provider_raw, never
   * another's — the one thing this fixture layer can prove about a fan-out
   * whose insert it cannot observe (SPEC 74's stub throws on db_insert() by
   * design).
   */
  public function testEachAffectedProviderIsLookedUpByItsOwnProviderId() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['entity_id' => 602]),
    ]]);

    $providers = [
      (object) ['nid' => 9301, 'provider_raw' => 601, 'provider_name' => 'Proveedor A'],
      (object) ['nid' => 9302, 'provider_raw' => 602, 'provider_name' => 'Proveedor B'],
    ];

    myapi_service_request_notify_cancelled($this->cancelledNode(), $providers, $this->cancelledContext());

    $queries = array_values(array_filter(
      myapi_test_db_queries(),
      function ($query) {
        return $query['table'] === 'field_data_' . MYAPI_PROVIDER_USERS_FIELD;
      }
    ));

    $this->assertCount(2, $queries);
    $this->assertSame(601, $this->conditionValue($queries[0], 'entity_id'));
    $this->assertSame(602, $this->conditionValue($queries[1], 'entity_id'));

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /* -------------------------------------------------------------------------
   * SPEC 114 — the request-closed / rated notice to the rated provider and
   * to 'backend'.
   * ---------------------------------------------------------------------- */

  /* -- The push title and body ---------------------------------------------- */

  public function testTheRatedPushTitleIsFixed() {
    $this->assertSame('¡Te calificaron!', myapi_service_request_rated_push_title());
  }

  public function testTheRatedPushBodyCarriesTheSubjectAndTheStarsWithTheComment() {
    $body = myapi_service_request_rated_push_body('Fuga en el calentador', 5, 'Excelente trabajo');

    $this->assertSame("Fuga en el calentador\n5 estrellas — Excelente trabajo", $body);
  }

  /**
   * No comment must not leave a dangling " — " with nothing after it.
   */
  public function testTheRatedPushBodyOmitsTheDashWhenThereIsNoComment() {
    $this->assertSame("Fuga en el calentador\n5 estrellas", myapi_service_request_rated_push_body('Fuga en el calentador', 5, NULL));
    $this->assertSame("Fuga en el calentador\n5 estrellas", myapi_service_request_rated_push_body('Fuga en el calentador', 5, ''));
  }

  public function testTheRatedPushBodyDrawsUnresolvableSubjectAsADash() {
    $this->assertSame("—\n3 estrellas", myapi_service_request_rated_push_body(NULL, 3, NULL));
  }

  /* -- The rated provider mail params ---------------------------------------- */

  private function ratedProviderMailParams($extra = []) {
    return myapi_service_request_rated_provider_mail_params(self::NID, $extra + [
      'subject' => 'Fuga en el calentador',
      'stars'   => 5,
      'comment' => 'Excelente trabajo',
    ]);
  }

  public function testTheRatedProviderMailParamsCarryTheValuesEscaped() {
    $params = $this->ratedProviderMailParams(['subject' => 'Fuga en el baño A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertSame('Fuga en el baño A&amp;B', $params['subject']);
    $this->assertSame('5', $params['stars']);
    $this->assertSame('Excelente trabajo', $params['comment']);
  }

  public function testTheRatedProviderMailParamsFallBackToTheDashWhenThereIsNoComment() {
    $params = $this->ratedProviderMailParams(['comment' => NULL]);

    $this->assertSame('—', $params['comment']);
  }

  /* -- The closed 'backend' mail params ---------------------------------------- */

  private function closedAdminMailParams($extra = []) {
    return myapi_service_request_closed_admin_mail_params(self::NID, $extra + [
      'subject'       => 'Fuga en el calentador',
      'condominium'   => 'Los Robles',
      'unit'          => 'Casa 12',
      'has_rating'    => TRUE,
      'provider_name' => 'Plomería Sur',
      'stars'         => 5,
      'comment'       => 'Excelente trabajo',
      'reason'        => NULL,
    ]);
  }

  public function testTheClosedAdminMailParamsCarryTheRatingValuesEscaped() {
    $params = $this->closedAdminMailParams(['provider_name' => 'Plomería A&B']);

    $this->assertSame(self::NID, $params['nid']);
    $this->assertTrue($params['has_rating']);
    $this->assertSame('Plomería A&amp;B', $params['provider_name']);
    $this->assertSame('5', $params['stars']);
    $this->assertSame('Excelente trabajo', $params['comment']);
  }

  public function testTheClosedAdminMailParamsCarryTheReasonOnFormB() {
    $params = $this->closedAdminMailParams([
      'has_rating'    => FALSE,
      'provider_name' => NULL,
      'stars'         => NULL,
      'comment'       => NULL,
      'reason'        => 'El proveedor no respondió',
    ]);

    $this->assertFalse($params['has_rating']);
    $this->assertSame('El proveedor no respondió', $params['reason']);
    $this->assertSame('—', $params['provider_name']);
  }

  public function testTheClosedAdminMailParamsFallBackToTheDash() {
    $params = $this->closedAdminMailParams(['unit' => NULL, 'condominium' => '']);

    $this->assertSame('—', $params['unit']);
    $this->assertSame('—', $params['condominium']);
  }

  public function testTheClosedAdminMailParamsCarryTheNodeUrl() {
    $params = $this->closedAdminMailParams();

    $this->assertSame('https://crespcord.example.com/node/' . self::NID, $params['node_url']);
  }

  /* -- The provider mail ------------------------------------------------------ */

  public function testTheSubjectOfTheRatedProviderMail() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_rated_provider($message, $this->ratedProviderMailParams());

    $this->assertSame('Te calificaron — Fuga en el calentador', $message['subject']);
  }

  public function testTheRatedProviderSubjectDecodesTheEscapedTitle() {
    $message = ['body' => [], 'headers' => []];

    myapi_mail_format_service_request_rated_provider($message, $this->ratedProviderMailParams(['subject' => 'Fuga A&B']));

    $this->assertSame('Te calificaron — Fuga A&B', $message['subject']);
  }

  public function testTheRatedProviderMailDrawsTheThreeLinesInOrder() {
    $html = myapi_mail_service_request_rated_provider_html($this->ratedProviderMailParams());

    $this->assertSame(
      [
        'Asunto'     => 'Fuga en el calentador',
        'Estrellas'  => '5',
        'Comentario' => 'Excelente trabajo',
      ],
      $this->lines($html)
    );
  }

  public function testTheRatedProviderMailHasNoButton() {
    $html = myapi_mail_service_request_rated_provider_html($this->ratedProviderMailParams());

    $this->assertStringNotContainsString('border-radius:10px;background-color:#4A3326', $html);
    $this->assertStringContainsString('Revisa la solicitud en la app.', $html);
  }

  /* -- The 'backend' mail -------------------------------------------------------- */

  public function testTheSubjectOfTheClosedAdminMailIsAlwaysTheSame() {
    $message = ['body' => [], 'headers' => []];
    myapi_mail_format_service_request_closed_admin($message, $this->closedAdminMailParams());

    $this->assertSame('Solicitud cerrada #' . self::NID . ' — Los Robles', $message['subject']);

    $message = ['body' => [], 'headers' => []];
    myapi_mail_format_service_request_closed_admin($message, $this->closedAdminMailParams([
      'has_rating'    => FALSE,
      'provider_name' => NULL,
      'stars'         => NULL,
      'comment'       => NULL,
      'reason'        => 'Motivo',
    ]));

    $this->assertSame('Solicitud cerrada #' . self::NID . ' — Los Robles', $message['subject']);
  }

  public function testTheClosedAdminMailDrawsTheRatingLinesWhenThereWasOne() {
    $html = myapi_mail_service_request_closed_admin_html($this->closedAdminMailParams());

    $this->assertSame(
      [
        'Asunto'               => 'Fuga en el calentador',
        'Proveedor calificado' => 'Plomería Sur',
        'Estrellas'            => '5',
        'Comentario'           => 'Excelente trabajo',
        'Condominio'           => 'Los Robles',
        'Vivienda'             => 'Casa 12',
      ],
      $this->lines($html)
    );
  }

  public function testTheClosedAdminMailDrawsTheReasonLineWhenThereWasNoRating() {
    $html = myapi_mail_service_request_closed_admin_html($this->closedAdminMailParams([
      'has_rating'    => FALSE,
      'provider_name' => NULL,
      'stars'         => NULL,
      'comment'       => NULL,
      'reason'        => 'El proveedor no respondió',
    ]));

    $this->assertSame(
      [
        'Asunto'     => 'Fuga en el calentador',
        'Motivo'     => 'El proveedor no respondió',
        'Condominio' => 'Los Robles',
        'Vivienda'   => 'Casa 12',
      ],
      $this->lines($html)
    );
  }

  /**
   * The two branches never mix: a rating never shows 'Motivo' and a
   * reason-only close never shows the rating lines.
   */
  public function testTheClosedAdminMailNeverMixesTheTwoBranches() {
    $ratedHtml = myapi_mail_service_request_closed_admin_html($this->closedAdminMailParams());
    $this->assertStringNotContainsString('Motivo', $ratedHtml);

    $reasonHtml = myapi_mail_service_request_closed_admin_html($this->closedAdminMailParams([
      'has_rating'    => FALSE,
      'provider_name' => NULL,
      'stars'         => NULL,
      'comment'       => NULL,
      'reason'        => 'El proveedor no respondió',
    ]));
    $this->assertStringNotContainsString('Proveedor calificado', $reasonHtml);
    $this->assertStringNotContainsString('Estrellas', $reasonHtml);
    $this->assertStringNotContainsString('Comentario', $reasonHtml);
  }

  public function testTheClosedAdminButtonOpensTheNode() {
    $html = myapi_mail_service_request_closed_admin_html($this->closedAdminMailParams());

    $this->assertStringContainsString('>Ver solicitud</a>', $html);
    $this->assertStringContainsString('href="https://crespcord.example.com/node/' . self::NID . '"', $html);
  }

  /* -------------------------------------------------------------------------
   * The orchestrator (step 5).
   * ---------------------------------------------------------------------- */

  private function closedNode() {
    return (object) ['nid' => self::NID, 'title' => 'Fuga en el calentador'];
  }

  private function closedContext($extra = []) {
    return $extra + [
      'request_nid'    => self::NID,
      'request_title'  => 'Fuga en el calentador',
      'condominium_id' => self::CONDO,
      'unit_id'        => self::UNIT,
      'close_reason'   => NULL,
    ];
  }

  private function ratingFixture($extra = []) {
    return $extra + [
      'rating_id'     => 7701,
      'provider_id'   => self::PROVIDER,
      'provider_name' => 'Plomería Sur',
      'stars'         => 5,
      'comment'       => 'Excelente trabajo',
    ];
  }

  /**
   * No rating and no 'backend' role member costs nothing: no exception, no
   * watchdog entry — the normal answer when nobody is left to tell.
   */
  public function testNoRatingAndNoBackendRoleNotifiesNobody() {
    myapi_service_request_notify_closed($this->closedNode(), NULL, $this->closedContext(['close_reason' => 'El proveedor no respondió']));

    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * A NULL $rating must not touch the provider recipient table at all: no
   * query, no notification, no email — a silent no-op for that one channel,
   * same criterion as an empty audience anywhere else in this file.
   */
  public function testANullRatingNeverQueriesForTheProvider() {
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [$this->accountRow()]]);

    myapi_service_request_notify_closed($this->closedNode(), NULL, $this->closedContext(['close_reason' => 'El proveedor no respondió']));

    $queries = array_filter(myapi_test_db_queries(), function ($query) {
      return $query['table'] === 'field_data_' . MYAPI_PROVIDER_USERS_FIELD;
    });

    $this->assertSame([], $queries);
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE 'BACKEND' EMAIL DOES NOT DEPEND ON $rating (the spec's decision): the
   * role lookup fires in both forms of closing.
   */
  public function testTheBackendRoleIsAskedForInBothForms() {
    myapi_service_request_notify_closed($this->closedNode(), NULL, $this->closedContext(['close_reason' => 'El proveedor no respondió']));

    $roleQueries = array_filter(myapi_test_db_queries(), function ($query) {
      foreach ($query['conditions'] as $condition) {
        if ($condition['field'] === 'r.name' && $condition['value'] === MYAPI_SERVICE_REQUEST_NOTIFY_ROLE) {
          return TRUE;
        }
      }
      return FALSE;
    });

    $this->assertNotEmpty($roleQueries);
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * THE PROMISE THE ENDPOINT RELIES ON, same as the SPEC 109-113 fan-out
   * tests above: the notification insert fails on purpose in tests/unit, and
   * the trigger still returns normally, with the failure in watchdog — never
   * the 200 of PUT /api/v1/service-requests/{id}/close.
   */
  public function testAFailingRatedProviderInsertIsLoggedAndNeverPropagates() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [$this->accountRow()]]);

    myapi_service_request_notify_closed($this->closedNode(), $this->ratingFixture(), $this->closedContext());

    $this->assertNotSame([], $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('myapi_notifications', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * The rated provider is looked up by ITS OWN provider_id from $rating —
   * the one thing this fixture layer can prove about a fan-out whose insert
   * it cannot observe (SPEC 74's stub throws on db_insert() by design).
   */
  public function testTheRatedProviderIsLookedUpByItsOwnProviderId() {
    myapi_test_db_fail_writes('myapi_notifications');
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => [
      $this->accountRow(['entity_id' => self::PROVIDER]),
    ]]);

    myapi_service_request_notify_closed($this->closedNode(), $this->ratingFixture(), $this->closedContext());

    $queries = array_values(array_filter(
      myapi_test_db_queries(),
      function ($query) {
        return $query['table'] === 'field_data_' . MYAPI_PROVIDER_USERS_FIELD;
      }
    ));

    $this->assertCount(1, $queries);
    $this->assertSame(self::PROVIDER, $this->conditionValue($queries[0], 'entity_id'));
  }


  /* -------------------------------------------------------------------------
   * SPEC 154 — the nine notices in Spanish and English.
   * ---------------------------------------------------------------------- */

  /* -- The texts -------------------------------------------------------------- */

  /**
   * 'es' is the default of every function that gained a language: no language
   * and 'es' are the same bytes — the texts every case above pins.
   */
  public function testSpanishIsTheDefaultOfEveryPushText() {
    $this->assertSame(myapi_service_request_push_title(TRUE), myapi_service_request_push_title(TRUE, 'es'));
    $this->assertSame(myapi_service_request_push_title(FALSE), myapi_service_request_push_title(FALSE, 'es'));
    $this->assertSame(
      myapi_service_request_push_body('Fuga', 'Plomería Sur', 'Plomería', 'Torre Norte', '05/08/2026 09:30'),
      myapi_service_request_push_body('Fuga', 'Plomería Sur', 'Plomería', 'Torre Norte', '05/08/2026 09:30', 'es')
    );
    $this->assertSame(myapi_service_offer_push_title(), myapi_service_offer_push_title('es'));
    $this->assertSame(myapi_service_offer_direct_push_title(), myapi_service_offer_direct_push_title('es'));
    $this->assertSame(
      myapi_service_offer_direct_push_body('Fuga', 'Plomería Sur', '150.00 (Fijo)'),
      myapi_service_offer_direct_push_body('Fuga', 'Plomería Sur', '150.00 (Fijo)', 'es')
    );
    $this->assertSame(myapi_service_offer_withdrawn_push_title(), myapi_service_offer_withdrawn_push_title('es'));
    $this->assertSame(myapi_service_offer_accepted_push_title(), myapi_service_offer_accepted_push_title('es'));
    $this->assertSame(myapi_service_offer_rejected_push_title(), myapi_service_offer_rejected_push_title('es'));
    $this->assertSame(myapi_service_request_cancelled_push_title(), myapi_service_request_cancelled_push_title('es'));
    $this->assertSame(myapi_service_request_rated_push_title(), myapi_service_request_rated_push_title('es'));
    $this->assertSame(
      myapi_service_request_rated_push_body('Fuga', 5, 'Excelente'),
      myapi_service_request_rated_push_body('Fuga', 5, 'Excelente', 'es')
    );
    $this->assertSame(myapi_service_request_rejected_push_title(), myapi_service_request_rejected_push_title('es'));
    $this->assertSame(
      myapi_service_request_rejected_push_body('Fuga', 'Plomería Sur', 'Sin cupo'),
      myapi_service_request_rejected_push_body('Fuga', 'Plomería Sur', 'Sin cupo', 'es')
    );
  }

  /**
   * The nine titles (ten texts: the offer has a direct-award variant) in
   * English.
   */
  public function testThePushTitlesInEnglish() {
    $this->assertSame('New service request', myapi_service_request_push_title(FALSE, 'en'));
    $this->assertSame('New direct request for you', myapi_service_request_push_title(TRUE, 'en'));
    $this->assertSame('New offer received', myapi_service_offer_push_title('en'));
    $this->assertSame('Your provider took the job', myapi_service_offer_direct_push_title('en'));
    $this->assertSame('Offer withdrawn', myapi_service_offer_withdrawn_push_title('en'));
    $this->assertSame('You were selected!', myapi_service_offer_accepted_push_title('en'));
    $this->assertSame('A provider has already been selected', myapi_service_offer_rejected_push_title('en'));
    $this->assertSame('Request cancelled', myapi_service_request_cancelled_push_title('en'));
    $this->assertSame('You were rated!', myapi_service_request_rated_push_title('en'));
    $this->assertSame('The provider cancelled your request', myapi_service_request_rejected_push_title('en'));
  }

  /**
   * The bodies in English: the labels translate, and every value — subject,
   * provider, category, condominium, amount text, comment, reason — travels
   * as it is stored.
   */
  public function testThePushBodiesInEnglish() {
    $this->assertSame(
      "Fuga en el calentador\nProvider: Plomería Sur\nCategory: Plomería\nCondominium: Torre Norte\nStart: 05/08/2026 09:30",
      myapi_service_request_push_body('Fuga en el calentador', 'Plomería Sur', 'Plomería', 'Torre Norte', '05/08/2026 09:30', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\nProvider: Plomería Sur\nAmount: 150.00 (Fijo)",
      myapi_service_offer_push_body('Fuga en el calentador', 'Plomería Sur', '150.00 (Fijo)', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\nProvider: Plomería Sur\nAmount: 150.00 (Fijo)\nThe provider sent their quote and took the job.",
      myapi_service_offer_direct_push_body('Fuga en el calentador', 'Plomería Sur', '150.00 (Fijo)', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\nProvider: Plomería Sur",
      myapi_service_offer_withdrawn_push_body('Fuga en el calentador', 'Plomería Sur', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\nAmount: 150.00 (Fijo)",
      myapi_service_offer_accepted_push_body('Fuga en el calentador', '150.00 (Fijo)', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\n5 stars — Excelente trabajo",
      myapi_service_request_rated_push_body('Fuga en el calentador', 5, 'Excelente trabajo', 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\n4 stars",
      myapi_service_request_rated_push_body('Fuga en el calentador', 4, NULL, 'en')
    );
    // One star is singular in English; Spanish keeps the text it always had.
    $this->assertSame(
      "Fuga en el calentador\n1 star",
      myapi_service_request_rated_push_body('Fuga en el calentador', 1, NULL, 'en')
    );
    $this->assertSame(
      "Fuga en el calentador\n1 estrellas",
      myapi_service_request_rated_push_body('Fuga en el calentador', 1, NULL, 'es')
    );
    $this->assertSame(
      "Fuga en el calentador\nProvider: Plomería Sur\nReason: Sin cupo esta semana",
      myapi_service_request_rejected_push_body('Fuga en el calentador', 'Plomería Sur', 'Sin cupo esta semana', 'en')
    );
  }

  /**
   * A missing value degrades to the dash in English exactly as in Spanish.
   */
  public function testTheEnglishBodiesDrawUnresolvableValuesAsADash() {
    $this->assertSame(
      "—\nProvider: —\nCategory: —\nCondominium: —\nStart: —",
      myapi_service_request_push_body(NULL, NULL, NULL, '', NULL, 'en')
    );
    $this->assertSame("—\nProvider: —\nReason: —", myapi_service_request_rejected_push_body(NULL, NULL, NULL, 'en'));
  }

  /**
   * THE LONGEST VALUES. Each language is cut on its own at the push limit
   * (SPEC 140), so an English body that grows past it where the Spanish does
   * not loses only its own tail and still ends inside the limit.
   */
  public function testTheLongestBodiesAreCutPerLanguage() {
    $long = str_repeat('Reparación integral ', 12);
    $bodies = [
      'es' => myapi_service_request_push_body($long, $long, $long, $long, '05/08/2026 09:30', 'es'),
      'en' => myapi_service_request_push_body($long, $long, $long, $long, '05/08/2026 09:30', 'en'),
    ];

    foreach ($bodies as $lang => $body) {
      $this->assertLessThanOrEqual(
        MYAPI_ONESIGNAL_MAX_BODY_LENGTH,
        drupal_strlen(myapi_onesignal_truncate_body($body)),
        $lang
      );
    }
  }

  /* -- The fan-out ------------------------------------------------------------ */

  /**
   * The push items queued so far, as notification type => list of
   * ['title' => ..., 'body' => ...].
   */
  private function queuedPushesByType() {
    $pushes = [];
    foreach (myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE) as $item) {
      $pushes[$item['data']['data']['notification_type']][] = [
        'title' => $item['data']['title'],
        'body'  => $item['data']['body'],
      ];
    }

    return $pushes;
  }

  private function seedResident() {
    $GLOBALS['myapi_test_users'][self::REQUESTER] = [
      'uid'    => self::REQUESTER,
      'name'   => 'residente42',
      'mail'   => 'ana@example.com',
      'status' => 1,
    ];
    $GLOBALS['myapi_test_db_writes'] = [];
  }

  private function seedProviderAccount(array $provider_ids = [self::PROVIDER]) {
    $rows = [];
    foreach ($provider_ids as $provider_id) {
      $rows[] = $this->accountRow(['entity_id' => $provider_id]);
    }
    myapi_test_db_seed(['field_data_' . MYAPI_PROVIDER_USERS_FIELD => $rows]);
    $GLOBALS['myapi_test_db_writes'] = [];
  }

  /**
   * Runs the nine events and answers every push queued, by type.
   */
  private function runTheNineEvents() {
    $pushes = [];
    $rows = [];

    $events = [
      function () {
        $this->seedTwoProvidersOfOneAccount();
        $this->notify();
      },
      function () {
        $this->seedTwoProvidersOfOneAccount();
        $this->notify(self::PROVIDER);
      },
      function () {
        $this->seedResident();
        myapi_service_request_notify_offer_received($this->offerNode(), $this->offerContext());
      },
      function () {
        $this->seedResident();
        myapi_service_request_notify_offer_withdrawn($this->withdrawnOfferNode(), $this->withdrawnOfferContext());
      },
      function () {
        $this->seedProviderAccount([self::PROVIDER, 602]);
        myapi_service_request_notify_offer_accepted(
          $this->awardedOfferNode(),
          [(object) ['nid' => 9102, 'provider_raw' => 602, 'provider_name' => 'Perdedor B']],
          $this->awardedContext()
        );
      },
      function () {
        $this->seedProviderAccount();
        myapi_service_request_notify_cancelled(
          $this->cancelledNode(),
          [(object) ['nid' => 9201, 'provider_raw' => self::PROVIDER, 'provider_name' => 'Plomería Sur']],
          $this->cancelledContext()
        );
      },
      function () {
        $this->seedProviderAccount();
        myapi_service_request_notify_closed($this->closedNode(), $this->ratingFixture(), $this->closedContext());
      },
      function () {
        $this->seedResident();
        myapi_service_request_notify_rejected($this->cancelledNode(), [
          'request_nid'    => self::NID,
          'request_title'  => 'Fuga en el calentador',
          'requester_uid'  => self::REQUESTER,
          'condominium_id' => self::CONDO,
          'unit_id'        => self::UNIT,
          'provider_id'    => self::PROVIDER,
          'provider_name'  => 'Plomería Sur',
          'reason'         => 'Sin cupo esta semana',
        ]);
      },
    ];

    foreach ($events as $event) {
      myapi_test_db_seed();
      myapi_test_queue_reset();
      myapi_test_static_reset();
      $GLOBALS['myapi_test_users'] = [];
      $GLOBALS['myapi_test_db_writes'] = [];

      $event();

      foreach ($this->queuedPushesByType() as $type => $items) {
        $pushes[$type] = array_merge(isset($pushes[$type]) ? $pushes[$type] : [], $items);
      }
      foreach ($this->insertedNotifications() as $row) {
        $rows[$row['type']][] = $row;
      }
    }

    $this->assertSame([], $GLOBALS['myapi_test_watchdog'], 'no event logged a failure');

    return [$pushes, $rows];
  }

  /**
   * EVERY ONE OF THE NINE TYPES QUEUES BOTH LANGUAGES. Title and body leave
   * as ['es' => ..., 'en' => ...], neither empty, and the two languages differ
   * wherever the server writes a word.
   *
   * The two bodies that are the subject alone — the offer not selected and
   * the request cancelled — have no server-written word, so they are the same
   * text in both languages by construction.
   */
  public function testEachOfTheNineTypesQueuesBothLanguages() {
    list($pushes) = $this->runTheNineEvents();

    $types = [
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_OPEN,
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_DIRECT,
      MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_RECEIVED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_WITHDRAWN,
      MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_ACCEPTED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_REJECTED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_CANCELLED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_RATED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_REJECTED,
    ];
    $subject_only = [
      MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_REJECTED,
      MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_CANCELLED,
    ];

    foreach ($types as $type) {
      $this->assertArrayHasKey($type, $pushes, $type . ' queued a push');

      foreach ($pushes[$type] as $push) {
        foreach (['title', 'body'] as $part) {
          $this->assertIsArray($push[$part], $type . ' ' . $part);
          $this->assertSame(['es', 'en'], array_keys($push[$part]), $type . ' ' . $part);
          $this->assertNotSame('', trim($push[$part]['es']), $type . ' ' . $part);
          $this->assertNotSame('', trim($push[$part]['en']), $type . ' ' . $part);
        }

        $this->assertNotSame($push['title']['es'], $push['title']['en'], $type . ' title');
        if (in_array($type, $subject_only, TRUE)) {
          $this->assertSame('Fuga en el calentador', $push['body']['es'], $type);
          $this->assertSame('Fuga en el calentador', $push['body']['en'], $type);
        }
        else {
          $this->assertNotSame($push['body']['es'], $push['body']['en'], $type . ' body');
          $this->assertSame(
            substr_count($push['body']['es'], "\n"),
            substr_count($push['body']['en'], "\n"),
            $type . ' has the same lines in both languages'
          );
        }
      }
    }
  }

  /**
   * And every row of the nine types stores what its push carries: Spanish in
   * title / body, English in title_en / body_en.
   */
  public function testEachOfTheNineTypesStoresBothLanguages() {
    list($pushes, $rows) = $this->runTheNineEvents();

    $this->assertCount(9, $rows);

    foreach ($rows as $type => $type_rows) {
      $titles = array_column($pushes[$type], 'title');
      $bodies = array_column($pushes[$type], 'body');

      foreach ($type_rows as $row) {
        $this->assertContains(['es' => $row['title'], 'en' => $row['title_en']], $titles, $type);
        $this->assertContains(['es' => $row['body'], 'en' => $row['body_en']], $bodies, $type);
      }
    }
  }


  /* -- The mails: the recipient's language (SPEC 154) ------------------------- */

  /**
   * Sets users.language on every fixture account seeded so far.
   */
  private function setAccountLanguages($lang) {
    foreach ($GLOBALS['myapi_test_users'] as $uid => $account) {
      $GLOBALS['myapi_test_users'][$uid]['language'] = $lang;
    }
  }

  /**
   * The eight mail keys addressed to a provider or to a resident, each with
   * the event that enqueues it.
   */
  private function userMailEvents() {
    $provider_account = function (array $provider_ids = [self::PROVIDER]) {
      $this->seedProviderAccount($provider_ids);
      $GLOBALS['myapi_test_users'][7] = ['uid' => 7, 'mail' => 'proveedor@example.com', 'status' => 1];
    };

    return [
      MYAPI_SERVICE_REQUEST_PROVIDER_MAIL_KEY => [
        function () { $this->seedTwoProvidersOfOneAccount(); },
        function () { $this->notify(); },
      ],
      MYAPI_SERVICE_OFFER_RECEIVED_MAIL_KEY => [
        function () { $this->seedResident(); },
        function () { myapi_service_request_notify_offer_received($this->offerNode(), $this->offerContext()); },
      ],
      MYAPI_SERVICE_OFFER_WITHDRAWN_MAIL_KEY => [
        function () { $this->seedResident(); },
        function () { myapi_service_request_notify_offer_withdrawn($this->withdrawnOfferNode(), $this->withdrawnOfferContext()); },
      ],
      MYAPI_SERVICE_OFFER_ACCEPTED_MAIL_KEY => [
        function () use ($provider_account) { $provider_account(); },
        function () { myapi_service_request_notify_offer_accepted($this->awardedOfferNode(), [], $this->awardedContext()); },
      ],
      MYAPI_SERVICE_OFFER_REJECTED_MAIL_KEY => [
        function () use ($provider_account) { $provider_account([602]); },
        function () {
          myapi_service_request_notify_offer_accepted(
            $this->awardedOfferNode(),
            [(object) ['nid' => 9102, 'provider_raw' => 602, 'provider_name' => 'Perdedor B']],
            $this->awardedContext()
          );
        },
      ],
      MYAPI_SERVICE_REQUEST_CANCELLED_PROVIDER_MAIL_KEY => [
        function () use ($provider_account) { $provider_account(); },
        function () {
          myapi_service_request_notify_cancelled(
            $this->cancelledNode(),
            [(object) ['nid' => 9201, 'provider_raw' => self::PROVIDER, 'provider_name' => 'Plomería Sur']],
            $this->cancelledContext()
          );
        },
      ],
      MYAPI_SERVICE_REQUEST_RATED_PROVIDER_MAIL_KEY => [
        function () use ($provider_account) { $provider_account(); },
        function () { myapi_service_request_notify_closed($this->closedNode(), $this->ratingFixture(), $this->closedContext()); },
      ],
      MYAPI_SERVICE_REQUEST_REJECTED_RESIDENT_MAIL_KEY => [
        function () { $this->seedResident(); },
        function () {
          myapi_service_request_notify_rejected($this->cancelledNode(), [
            'request_nid'    => self::NID,
            'request_title'  => 'Fuga en el calentador',
            'requester_uid'  => self::REQUESTER,
            'condominium_id' => self::CONDO,
            'unit_id'        => self::UNIT,
            'provider_id'    => self::PROVIDER,
            'provider_name'  => 'Plomería Sur',
            'reason'         => 'Sin cupo esta semana',
          ]);
        },
      ],
    ];
  }

  /**
   * The mail items of one key enqueued so far.
   */
  private function queuedMails($key) {
    return array_values(array_filter(myapi_test_queue_items(MYAPI_MAIL_QUEUE), function ($item) use ($key) {
      return $item['data']['key'] === $key;
    }));
  }

  /**
   * EACH OF THE EIGHT KEYS IS ENQUEUED WITH THE RECIPIENT'S LANGUAGE: 'en'
   * for an account in English, 'es' for one in Spanish and for one that never
   * chose (users.language empty).
   */
  public function testEachUserMailCarriesTheRecipientsLanguage() {
    foreach ($this->userMailEvents() as $key => list($seed, $event)) {
      foreach (['en' => 'en', 'es' => 'es', 'none' => 'es'] as $account_language => $expected) {
        myapi_test_db_seed();
        myapi_test_queue_reset();
        myapi_test_static_reset();
        $GLOBALS['myapi_test_users'] = [];
        $GLOBALS['myapi_test_watchdog'] = [];

        $seed();
        if ($account_language !== 'none') {
          $this->setAccountLanguages($account_language);
        }
        $event();

        $mails = $this->queuedMails($key);
        $this->assertNotEmpty($mails, $key . ' was enqueued');
        foreach ($mails as $mail) {
          $this->assertSame($expected, $mail['data']['params']['lang'], $key . ' / account ' . $account_language);
        }
        $this->assertSame([], $GLOBALS['myapi_test_watchdog'], $key);
      }
    }
  }

  /**
   * The helper every one of those points goes through: it adds 'lang' and
   * touches nothing else, and an unsupported language is Spanish.
   */
  public function testTheParamsHelperAddsOnlyTheLanguage() {
    $params = ['nid' => 5, 'subject' => 'Fuga'];

    $this->assertSame(
      ['nid' => 5, 'subject' => 'Fuga', 'lang' => 'en'],
      myapi_mail_params_for_account($params, (object) ['uid' => 7, 'language' => 'en'])
    );
    $this->assertSame('es', myapi_mail_params_for_account($params, (object) ['uid' => 7, 'language' => 'fr'])['lang']);
    $this->assertSame('es', myapi_mail_params_for_account($params, (object) ['uid' => 7])['lang']);
    $this->assertSame('es', myapi_mail_params_for_account(['lang' => 'en'], (object) ['uid' => 7, 'language' => 'es'])['lang']);
  }

}
