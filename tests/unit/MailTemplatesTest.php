<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.mail.inc';

/**
 * Unit tests for the HTML email templates (SPECS 07, 48, 50, 68 and 71,
 * covered by SPEC 121).
 *
 * THE ONE OUTPUT OF THIS MODULE NOBODY EVER LOOKS AT AGAIN. An API response is
 * read by the app on every request and a back-office screen is read by an
 * operator every day; an email is composed once, sent once, and read by
 * somebody who cannot report a broken one back. Five of these templates had no
 * test at all.
 *
 * Three properties are worth naming, and each one is a way these files fail
 * silently:
 *
 *  - THE Content-Type HEADER IS THE WHOLE FEATURE. Drupal 7's DefaultMailSystem
 *    runs every body through drupal_html_to_text(); these keys are mapped to
 *    MyapiHtmlMailSystem so the markup survives, and each formatter sets
 *    'text/html' itself. A formatter that forgot it sends a wall of visible
 *    tags to a resident.
 *  - THE VALUES ARRIVE ALREADY ESCAPED, so the templates print them as they
 *    are. That is a contract between the notifier and the template, and the
 *    tests below assert both halves of it: what the template prints untouched,
 *    and the two places where it deliberately does NOT (nl2br over a
 *    description, and the catalogue copy that carries a literal <br>).
 *  - THE SUBJECT IS DECODED. A subject line is not HTML, so '&amp;' in it
 *    would be read literally by a mail client; every formatter runs
 *    decode_entities() over the escaped values before composing it. That is
 *    the one transformation that would be invisible in a body test.
 *
 * The layout itself — table-based, inline styles, no external assets — is
 * asserted only where it carries meaning (the document is a full HTML page,
 * the button points at the link, the logo is there). Pinning the palette would
 * be pinning a design decision to a test.
 */
class MailTemplatesTest extends TestCase {

  /**
   * Runs a formatter the way myapi_mail() does and answers the message.
   */
  private function format($formatter, array $params, $key = NULL) {
    $message = ['subject' => '', 'body' => [], 'headers' => []];

    if ($key === NULL) {
      $formatter($message, $params);
    }
    else {
      $formatter($message, $params, $key);
    }

    return $message;
  }

  /**
   * The body of a formatted message, as one string.
   */
  private function body(array $message) {
    return implode('', $message['body']);
  }

  /**
   * The params of a claim email, already escaped as the notifier hands them
   * over.
   */
  private function claimParams(array $overrides = []) {
    return $overrides + [
      'nid'            => 500,
      'type_label'     => 'Reclamo',
      'type_noun'      => 'reclamo',
      'subject'        => 'Fuga de agua en el pasillo',
      'subject_short'  => 'Fuga de agua en el pasillo',
      'condominium'    => 'Torre Andaluc&iacute;a',
      'status'         => 'Recibido',
      'reception_date' => '15/06/2026 10:30',
      'description'    => "Se ve agua desde ayer.\nEn el piso 3.",
      'name'           => 'Pablo',
    ];
  }

  /* -------------------------------------------------------------------------
   * The password reset email (SPEC 07).
   * ---------------------------------------------------------------------- */

  /**
   * The formatter sets the translated subject, one HTML body and the header
   * that keeps the markup alive.
   */
  public function testThePasswordResetFormatterSetsSubjectBodyAndHtmlHeader() {
    $message = $this->format('myapi_mail_format_password_reset', [
      'link' => 'https://crespcord.example.com/reset/abc',
      'minutes' => 30,
      'name' => 'Pablo',
      'language' => 'es',
    ]);

    $this->assertSame(myapi_t('password_reset_email_subject', [], 'es'), $message['subject']);
    $this->assertCount(1, $message['body']);
    $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type']);
  }

  /**
   * The body is a full HTML document with the branding, the greeting, the
   * expiry notice and the button pointing at the reset link.
   */
  public function testThePasswordResetBodyCarriesTheLinkAndTheExpiry() {
    $params = [
      'link' => 'https://crespcord.example.com/reset/abc',
      'minutes' => 30,
      'name' => 'Pablo',
      'language' => 'es',
    ];

    $html = myapi_mail_password_reset_html($params);

    $this->assertStringStartsWith('<!DOCTYPE html>', $html);
    $this->assertStringContainsString('<html lang="es"', $html);
    $this->assertStringContainsString('href="https://crespcord.example.com/reset/abc"', $html);
    $this->assertStringContainsString('30', $html, 'the expiry minutes');
    $this->assertStringContainsString('Pablo', $html);
    $this->assertStringContainsString(myapi_mail_logo_url(), $html);
  }

  /**
   * IT IS TRANSLATED, and the language travels into the <html lang> too — the
   * catalogue is what decides the copy, not the template.
   */
  public function testThePasswordResetEmailIsTranslated() {
    $params = ['link' => 'https://x/y', 'minutes' => 30, 'name' => 'Pablo', 'language' => 'en'];

    $english = myapi_mail_password_reset_html($params);
    $params['language'] = 'es';
    $spanish = myapi_mail_password_reset_html($params);

    $this->assertStringContainsString('<html lang="en"', $english);
    $this->assertNotSame($english, $spanish, 'the two languages produce different copy');
    $this->assertStringContainsString(check_plain(myapi_t('password_reset_email_intro', [], 'en')), $english);
  }

  /**
   * THE LINK IS ESCAPED. It is built by the endpoint from a Drupal variable
   * and a token, and it lands inside an href — the one value of this template
   * that a template could break by trusting.
   */
  public function testThePasswordResetLinkIsEscaped() {
    $html = myapi_mail_password_reset_html([
      'link' => 'https://x/y?a=1&b=2"><script>alert(1)</script>',
      'minutes' => 30,
      'name' => 'Pablo',
      'language' => 'es',
    ]);

    $this->assertStringNotContainsString('<script>', $html);
    $this->assertStringContainsString('&amp;b=2', $html);
  }

  /* -------------------------------------------------------------------------
   * The reservation emails (SPECS 48 and 50).
   * ---------------------------------------------------------------------- */

  /**
   * The resident's email has two variants behind one formatter, and the KEY is
   * what chooses: the subject, the wording and the closing line.
   */
  public function testTheResidentReservationEmailHasTwoVariants() {
    $params = [
      'name' => 'Pablo Cordero',
      'area' => 'Piscina &amp; Jard&iacute;n',
      'condominium' => 'Torre Andaluc&iacute;a',
      'unit' => 'A-101',
      'date' => '15/06/2026',
      'schedule' => '10:00 - 11:30',
      'duration' => '1h 30min',
      'nid' => 800,
      'cancel_reason' => '',
    ];

    $created = $this->format('myapi_mail_format_reservation_user', $params, 'reservation_created_user');
    $cancelled = $this->format('myapi_mail_format_reservation_user', $params, 'reservation_cancelled_user');

    $this->assertStringStartsWith('Reserva confirmada — ', $created['subject']);
    $this->assertStringStartsWith('Reserva cancelada — ', $cancelled['subject']);
    $this->assertStringContainsString('ha sido confirmada', $this->body($created));
    $this->assertStringContainsString('cancelada', $this->body($cancelled));
    $this->assertSame('text/html; charset=UTF-8', $created['headers']['Content-Type']);
  }

  /**
   * THE SUBJECT IS DECODED and the body is not. A subject line is plain text
   * for a mail client, so '&amp;' in it would be read literally; the same
   * value inside the HTML body stays escaped.
   */
  public function testTheSubjectIsDecodedAndTheBodyIsNot() {
    $params = [
      'name' => 'Pablo', 'area' => 'Piscina &amp; Jard&iacute;n', 'condominium' => 'Torre',
      'unit' => 'A-101', 'date' => '15/06/2026', 'schedule' => '10:00 - 11:30',
      'duration' => '1h 30min', 'nid' => 800, 'cancel_reason' => '',
    ];

    $message = $this->format('myapi_mail_format_reservation_user', $params, 'reservation_created_user');

    $this->assertStringContainsString('Piscina & Jardín', $message['subject']);
    $this->assertStringNotContainsString('&amp;', $message['subject']);
    $this->assertStringContainsString('Piscina &amp; Jard&iacute;n', $this->body($message), 'the body keeps the escaping');
  }

  /**
   * The body prints the six data lines the resident needs and the reservation
   * number.
   */
  public function testTheResidentEmailPrintsItsDataLines() {
    $html = myapi_mail_reservation_user_html([
      'name' => 'Pablo Cordero', 'area' => 'Piscina', 'condominium' => 'Torre Andalucía',
      'unit' => 'A-101', 'date' => '15/06/2026', 'schedule' => '10:00 - 11:30',
      'duration' => '1h 30min', 'nid' => 800, 'cancel_reason' => '',
    ], FALSE);

    foreach (['Pablo Cordero', 'Piscina', 'Torre Andalucía', 'A-101', '15/06/2026', '10:00 - 11:30', '1h 30min', '800'] as $value) {
      $this->assertStringContainsString($value, $html, $value);
    }
    $this->assertStringStartsWith('<!DOCTYPE html>', $html);
  }

  /**
   * THE 'Motivo' LINE APPEARS ONLY ON A CANCELLATION THAT HAS ONE. An empty
   * string is what keeps it out, which is exactly what the notifier passes on
   * a creation.
   */
  public function testTheReasonLineAppearsOnlyWhenThereIsOne() {
    $params = [
      'name' => 'Pablo', 'area' => 'Piscina', 'condominium' => 'Torre', 'unit' => 'A-101',
      'date' => '15/06/2026', 'schedule' => '10:00 - 11:30', 'duration' => '1h 30min',
      'nid' => 800, 'cancel_reason' => 'Mantenimiento imprevisto',
    ];

    $with = myapi_mail_reservation_user_html($params, TRUE);
    $this->assertStringContainsString('Mantenimiento imprevisto', $with);

    $params['cancel_reason'] = '';
    $without = myapi_mail_reservation_user_html($params, TRUE);
    $this->assertStringNotContainsString('Motivo', $without);

    // THE TEMPLATE GATES THE LINE BY THE VARIANT since SPEC 122. It used to
    // print a reason whenever it was given one, and the creation email was
    // clean only because the NOTIFIER passes '' there
    // (myapi_reservation_enqueue_user_mail()) — belt without braces. Now a
    // creation drops the line even when a reason reaches it.
    $params['cancel_reason'] = 'Mantenimiento imprevisto';
    $creation = myapi_mail_reservation_user_html($params, FALSE);
    $this->assertStringNotContainsString('Mantenimiento imprevisto', $creation, 'never on a creation');
    $this->assertStringNotContainsString('Motivo', $creation);
  }

  /**
   * The 'backend' email carries the nid in its SUBJECT — the operator sorts
   * their inbox by it — and both of its variants share one formatter.
   */
  public function testTheBackendReservationEmailCarriesTheNidInTheSubject() {
    $params = [
      'nid' => 800, 'user' => 'Pablo Cordero', 'email' => 'p@example.com', 'unit' => 'A-101',
      'area' => 'Piscina', 'condominium' => 'Torre', 'date' => '15/06/2026',
      'schedule' => '10:00 – 11:30', 'duration' => '1h 30min', 'status' => 'Confirmada',
      'created' => '15/06/2026 09:00', 'node_url' => 'https://x/node/800',
      'cancelled_by' => 'Usuario', 'cancel_reason' => '',
    ];

    $created = $this->format('myapi_mail_format_reservation_admin', $params, 'reservation_created_admin');
    $cancelled = $this->format('myapi_mail_format_reservation_admin', $params, 'reservation_cancelled_admin');

    $this->assertStringStartsWith('Nueva reserva #800 — ', $created['subject']);
    $this->assertStringStartsWith('Reserva cancelada #800 — ', $cancelled['subject']);
    $this->assertStringContainsString('https://x/node/800', $this->body($created));
    $this->assertStringContainsString('p@example.com', $this->body($created));
  }

  /**
   * The shared HTML builder takes its lines from the caller, so a template
   * change reaches every reservation email at once.
   */
  public function testTheSharedReservationBuilderRendersWhatItIsGiven() {
    $html = myapi_mail_reservation_html(
      'Título',
      'Encabezado',
      'Una frase de contexto.',
      ['Área' => 'Piscina', 'Fecha' => '15/06/2026'],
      'Un pie de página',
      ['label' => 'Ver más', 'url' => 'https://x/node/800']
    );

    $this->assertStringStartsWith('<!DOCTYPE html>', $html);
    $this->assertStringContainsString('<title>Título</title>', $html);
    $this->assertStringContainsString('Encabezado', $html);
    $this->assertStringContainsString('Una frase de contexto.', $html);
    $this->assertStringContainsString('Área', $html);
    $this->assertStringContainsString('Piscina', $html);
    $this->assertStringContainsString('Un pie de página', $html);
    $this->assertStringContainsString('https://x/node/800', $html);
    $this->assertStringContainsString('Ver más', $html);
  }

  /**
   * The button is OPTIONAL: without it the document renders the same lines and
   * no link at all.
   */
  public function testTheButtonIsOptional() {
    $html = myapi_mail_reservation_html('T', 'H', 'I', ['A' => 'B'], 'F');

    $this->assertStringContainsString('B', $html);
    $this->assertStringNotContainsString('<a href', $html);
  }

  /* -------------------------------------------------------------------------
   * The claim emails (SPECS 68 and 71).
   * ---------------------------------------------------------------------- */

  /**
   * The requester's acknowledgement names the type and carries the context
   * sentence of a claim that was just received.
   */
  public function testTheClaimAcknowledgementNamesTheTypeAndTheSubject() {
    $message = $this->format('myapi_mail_format_claim_created_user', $this->claimParams());

    $this->assertSame('Reclamo recibido — Fuga de agua en el pasillo', $message['subject']);
    $this->assertStringContainsString('Hemos recibido tu reclamo', $this->body($message));
    $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type']);
  }

  /**
   * The neighbour's email is the SAME data block with a different context
   * sentence and a different subject — showing a neighbour less than the
   * requester would be pointless, since the claim is public.
   */
  public function testTheNeighbourEmailIsTheSameBlockWithAnotherIntro() {
    $params = $this->claimParams();

    $requester = $this->format('myapi_mail_format_claim_created_user', $params);
    $neighbour = $this->format('myapi_mail_format_claim_published_neighbour', $params);

    $this->assertSame('Nuevo reclamo en tu condominio — Fuga de agua en el pasillo', $neighbour['subject']);
    $this->assertStringContainsString('Se publicó un nuevo reclamo en tu condominio.', $this->body($neighbour));

    foreach (['Fuga de agua en el pasillo', 'Reclamo', 'Recibido', '15/06/2026 10:30'] as $value) {
      $this->assertStringContainsString($value, $this->body($requester), $value);
      $this->assertStringContainsString($value, $this->body($neighbour), $value);
    }
  }

  /**
   * THE DESCRIPTION KEEPS ITS LINE BREAKS. field_description is a textarea and
   * the breaks are part of what the resident wrote, so the template runs
   * nl2br() over the already-escaped value — the one deliberate exception to
   * "print what you were given".
   */
  public function testTheDescriptionKeepsItsLineBreaks() {
    $html = myapi_mail_claim_html($this->claimParams(), 'Intro.');

    $this->assertStringContainsString('<br', $html);
    $this->assertStringContainsString('Se ve agua desde ayer.', $html);
    $this->assertStringContainsString('En el piso 3.', $html);
  }

  /**
   * AN EMPTY DESCRIPTION DROPS ITS LINE rather than printing an empty block.
   */
  public function testAnEmptyDescriptionDropsItsLine() {
    $html = myapi_mail_claim_html($this->claimParams(['description' => '']), 'Intro.');

    $this->assertStringNotContainsString('Descripción', $html);
  }

  /**
   * The subject of the claim travels WHOLE in the data block; only the mail
   * subject line is the short one.
   */
  public function testTheSubjectTravelsWholeInTheBody() {
    $long = str_repeat('Fuga de agua en el pasillo del tercer piso. ', 5);
    $params = $this->claimParams(['subject' => $long, 'subject_short' => 'Fuga de agua en el pasi…']);

    $message = $this->format('myapi_mail_format_claim_created_user', $params);

    $this->assertStringContainsString('Fuga de agua en el pasi…', $message['subject']);
    $this->assertStringContainsString($long, $this->body($message), 'the body is not truncated');
  }

  /**
   * The transaction email has two variants behind one formatter, and both
   * carry the operator's comment WHOLE — there is no 200-character push budget
   * to respect in an email.
   */
  public function testTheTransactionEmailHasTwoVariantsAndCarriesTheCommentWhole() {
    $comment = str_repeat('Se envió al proveedor y quedamos a la espera de su visita. ', 6);
    $params = [
      'nid' => 500, 'type_label' => 'Reclamo', 'type_noun' => 'reclamo',
      'subject' => 'Fuga de agua', 'subject_short' => 'Fuga de agua',
      'status' => 'En proceso', 'date' => '15/06/2026 11:00', 'comment' => $comment,
      'name' => 'Pablo',
    ];

    $requester = $this->format('myapi_mail_format_claim_transaction_user', $params, 'claim_transaction_requester');
    $neighbour = $this->format('myapi_mail_format_claim_transaction_user', $params, 'claim_transaction_neighbour');

    $this->assertSame('Novedad en tu reclamo — Fuga de agua', $requester['subject']);
    $this->assertSame('Novedad en un reclamo de tu condominio — Fuga de agua', $neighbour['subject']);
    $this->assertStringContainsString($comment, $this->body($requester));
    $this->assertStringContainsString($comment, $this->body($neighbour));
  }

  /**
   * The back-office claim email is the one whose subject carries the NID and
   * the CONDOMINIUM instead of the claim's subject — it is the one an operator
   * files by.
   */
  public function testTheBackOfficeClaimEmailIsKeyedByNidAndCondominium() {
    $params = $this->claimParams([
      'visibility' => 'Pública', 'requester' => 'Pablo Cordero', 'email' => 'p@example.com',
      'node_url' => 'https://x/node/500', 'attachments' => '2 archivos',
    ]);

    $message = $this->format('myapi_mail_format_claim_created_admin', $params);

    $this->assertSame('Nuevo reclamo #500 — Torre Andalucía', $message['subject']);
    $this->assertStringContainsString('https://x/node/500', $this->body($message));
    $this->assertStringContainsString('p@example.com', $this->body($message));
    $this->assertStringContainsString('2 archivos', $this->body($message));
  }

  /**
   * The closing email is its own formatter and its own body, because the thing
   * being announced is different: the claim is done.
   */
  public function testTheClosingEmailIsItsOwnMessage() {
    $params = [
      'nid' => 500, 'type_label' => 'Reclamo', 'type_noun' => 'reclamo',
      'subject' => 'Fuga de agua', 'subject_short' => 'Fuga de agua',
      'requester' => 'Pablo Cordero', 'email' => 'p@example.com',
      'condominium' => 'Torre Andalucía', 'status' => 'Cerrado',
      // The closing note travels under 'comment', the same key the transaction
      // email uses — it IS the closing transaction's comment.
      'comment' => 'Resuelto por el conserje', 'date' => '16/06/2026 09:00',
      'node_url' => 'https://x/node/500',
    ];

    $message = $this->format('myapi_mail_format_claim_closed_admin', $params);

    $this->assertNotSame('', $message['subject']);
    $this->assertStringContainsString('500', $message['subject']);
    $this->assertStringContainsString('Resuelto por el conserje', $this->body($message));
    $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type']);
  }

  /**
   * The closing body carries the reason and the link, and stays a full HTML
   * document.
   */
  public function testTheClosingBodyCarriesTheReasonAndTheLink() {
    $html = myapi_mail_claim_closed_admin_html([
      'nid' => 500, 'type_label' => 'Reclamo', 'type_noun' => 'reclamo',
      'subject' => 'Fuga de agua', 'requester' => 'Pablo Cordero', 'email' => 'p@example.com',
      'condominium' => 'Torre Andalucía', 'status' => 'Cerrado',
      'comment' => 'Resuelto por el conserje', 'date' => '16/06/2026 09:00',
      'node_url' => 'https://x/node/500',
    ]);

    $this->assertStringStartsWith('<!DOCTYPE html>', $html);
    $this->assertStringContainsString('Resuelto por el conserje', $html);
    $this->assertStringContainsString('https://x/node/500', $html);
  }

  /* -------------------------------------------------------------------------
   * The contract, stated across every template.
   * ---------------------------------------------------------------------- */

  /**
   * EVERY FORMATTER SETS THE HTML CONTENT TYPE. Without it the body is run
   * through drupal_html_to_text() and the resident reads the markup.
   */
  public function testEveryFormatterSetsTheHtmlContentType() {
    $claim = $this->claimParams([
      'visibility' => 'Pública', 'requester' => 'Pablo', 'email' => 'p@example.com',
      'node_url' => 'https://x/node/500',
    ]);
    $reservation = [
      'name' => 'Pablo', 'area' => 'Piscina', 'condominium' => 'Torre', 'unit' => 'A-101',
      'date' => '15/06/2026', 'schedule' => '10:00 - 11:30', 'duration' => '1h 30min',
      'nid' => 800, 'cancel_reason' => '',
    ];
    $transaction = [
      'nid' => 500, 'type_label' => 'Reclamo', 'type_noun' => 'reclamo',
      'subject' => 'Fuga', 'subject_short' => 'Fuga', 'status' => 'En proceso',
      'date' => '15/06/2026', 'comment' => 'Comentario', 'name' => 'Pablo',
    ];

    $messages = [
      'password_reset' => $this->format('myapi_mail_format_password_reset', [
        'link' => 'https://x/y', 'minutes' => 30, 'name' => 'Pablo', 'language' => 'es',
      ]),
      'reservation_user'  => $this->format('myapi_mail_format_reservation_user', $reservation, 'reservation_created_user'),
      'claim_created'     => $this->format('myapi_mail_format_claim_created_user', $claim),
      'claim_neighbour'   => $this->format('myapi_mail_format_claim_published_neighbour', $claim),
      'claim_transaction' => $this->format('myapi_mail_format_claim_transaction_user', $transaction, 'claim_transaction_requester'),
      'claim_admin'       => $this->format('myapi_mail_format_claim_created_admin', $claim),
    ];

    foreach ($messages as $name => $message) {
      $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type'], $name);
      $this->assertNotSame('', $message['subject'], $name);
      $this->assertCount(1, $message['body'], $name . ': one body part');
      $this->assertStringStartsWith('<!DOCTYPE html>', $this->body($message), $name);
    }
  }

  /**
   * THE TEMPLATES PRINT WHAT THEY ARE GIVEN. Every value arrives escaped from
   * the notifier, so a template that escaped again would render '&amp;amp;' in
   * front of the reader. The two documented exceptions are elsewhere: nl2br()
   * over a description, and the catalogue copy of the reset signoff.
   */
  public function testTheTemplatesDoNotEscapeTwice() {
    $html = myapi_mail_claim_html($this->claimParams([
      'condominium' => 'Torre &amp; Cía',
      'subject'     => 'Fuga &lt;b&gt;grave&lt;/b&gt;',
      'description' => '',
    ]), 'Intro.');

    $this->assertStringContainsString('Torre &amp; Cía', $html);
    $this->assertStringNotContainsString('&amp;amp;', $html);
    $this->assertStringContainsString('Fuga &lt;b&gt;grave&lt;/b&gt;', $html);
    $this->assertStringNotContainsString('<b>grave</b>', $html, 'and nothing becomes live markup');
  }

  /* -------------------------------------------------------------------------
   * The fourteen end-user emails in the recipient's language (SPEC 154).
   * ---------------------------------------------------------------------- */

  /**
   * The fourteen keys addressed to a resident or a provider: the formatter of
   * each, its params as the notifier hands them over, and what the subject and
   * the body must say in each language.
   *
   * @return array  mail key => ['formatter', 'key' (third argument or NULL),
   *   'params', 'es' => [subject, body fragments], 'en' => [...]].
   */
  private function userMails() {
    $reservation = [
      'name' => 'Pablo', 'area' => 'Piscina', 'condominium' => 'Torre', 'unit' => 'A-101',
      'date' => '15/06/2026', 'schedule' => '10:00 - 11:30', 'duration' => '1h 30min',
      'nid' => 800, 'cancel_reason' => 'Mantenimiento',
    ];
    $claim = $this->claimParams();
    $transaction = [
      'nid' => 500, 'type_label' => 'Reclamo', 'type_noun' => 'reclamo',
      'subject' => 'Fuga', 'subject_short' => 'Fuga', 'status' => 'En proceso',
      'date' => '15/06/2026 10:30', 'comment' => 'Se revisó.', 'name' => 'Pablo',
    ];
    $service = [
      'nid' => 900, 'title' => 'Fuga en el calentador', 'subject' => 'Fuga en el calentador',
      'category' => 'Plomería', 'desired_start' => '05/08/2026 09:30', 'condominium' => 'Torre Norte',
      'provider_name' => 'Plomería Sur', 'amount_text' => '150.00', 'name' => 'Ana',
      'deep_link_url' => 'myapp://service-requests/900', 'stars' => '5', 'comment' => 'Excelente',
      'reason' => 'Sin cupo', 'is_direct' => FALSE, 'direct_award' => FALSE,
    ];

    return [
      'reservation_created_user' => [
        'formatter' => 'myapi_mail_format_reservation_user', 'key' => 'reservation_created_user', 'params' => $reservation,
        'es' => ['Reserva confirmada — Piscina, 15/06/2026', ['Hola Pablo', 'Tu reserva ha sido confirmada.', '>Área<', '>Vivienda<', '>Horario<', '>Duración<', 'Reserva #800']],
        'en' => ['Reservation confirmed — Piscina, 15/06/2026', ['Hello Pablo', 'Your reservation has been confirmed.', '>Area<', '>Unit<', '>Time<', '>Duration<', 'Reservation #800']],
      ],
      'reservation_cancelled_user' => [
        'formatter' => 'myapi_mail_format_reservation_user', 'key' => 'reservation_cancelled_user', 'params' => $reservation,
        'es' => ['Reserva cancelada — Piscina, 15/06/2026', ['Tu reserva ha sido cancelada por un operador.', '>Motivo<', 'Si crees que se trata de un error']],
        'en' => ['Reservation cancelled — Piscina, 15/06/2026', ['Your reservation has been cancelled by an operator.', '>Reason<', 'If you think this is a mistake']],
      ],
      'claim_created_requester' => [
        'formatter' => 'myapi_mail_format_claim_created_user', 'key' => NULL, 'params' => $claim,
        'es' => ['Reclamo recibido — Fuga de agua en el pasillo', ['Hola Pablo', 'Hemos recibido tu reclamo.', '>Asunto<', '>Tipo<', '>Estado<', '>Recibido el<', '>Descripción<']],
        'en' => ['Reclamo received — Fuga de agua en el pasillo', ['Hello Pablo', 'We have received your reclamo.', '>Subject<', '>Type<', '>Status<', '>Received on<', '>Description<']],
      ],
      'claim_published_neighbour' => [
        'formatter' => 'myapi_mail_format_claim_published_neighbour', 'key' => NULL, 'params' => ['name' => ''] + $claim,
        'es' => ['Nuevo reclamo en tu condominio — Fuga de agua en el pasillo', ['>Hola<', 'Se publicó un nuevo reclamo en tu condominio.']],
        'en' => ['New reclamo in your condominium — Fuga de agua en el pasillo', ['>Hello<', 'A new reclamo was published in your condominium.']],
      ],
      'claim_transaction_requester' => [
        'formatter' => 'myapi_mail_format_claim_transaction_user', 'key' => 'claim_transaction_requester', 'params' => $transaction,
        'es' => ['Novedad en tu reclamo — Fuga', ['Tu reclamo tiene una novedad.', '>Fecha<', '>Comentario<']],
        'en' => ['Update on your reclamo — Fuga', ['Your reclamo has an update.', '>Date<', '>Comment<']],
      ],
      'claim_transaction_neighbour' => [
        'formatter' => 'myapi_mail_format_claim_transaction_user', 'key' => 'claim_transaction_neighbour', 'params' => $transaction,
        'es' => ['Novedad en un reclamo de tu condominio — Fuga', ['Un reclamo de tu condominio tiene una novedad.']],
        'en' => ['Update on a reclamo in your condominium — Fuga', ['A reclamo in your condominium has an update.']],
      ],
      'service_request_provider' => [
        'formatter' => 'myapi_mail_format_service_request_provider', 'key' => NULL, 'params' => $service,
        'es' => ['Nueva solicitud de servicio — Fuga en el calentador', ['Solicitud #900', 'en una de tus categorías.', '>Proveedor<', '>Categoría<', '>Fecha de inicio<', 'Revisa la solicitud en la app.']],
        'en' => ['New service request — Fuga en el calentador', ['Request #900', 'in one of your categories.', '>Provider<', '>Category<', '>Start date<', 'Check the request in the app.']],
      ],
      'service_request_offer_resident' => [
        'formatter' => 'myapi_mail_format_service_request_offer_resident', 'key' => NULL, 'params' => $service,
        'es' => ['Nueva oferta recibida — Fuga en el calentador', ['Hola Ana', 'Recibiste una nueva oferta', '>Monto<', 'Ver solicitud', 'desde el botón de abajo.']],
        'en' => ['New offer received — Fuga en el calentador', ['Hello Ana', 'You received a new offer', '>Amount<', 'View request', 'from the button below.']],
      ],
      'service_request_offer_withdrawn_resident' => [
        'formatter' => 'myapi_mail_format_service_request_offer_withdrawn_resident', 'key' => NULL, 'params' => $service,
        'es' => ['Oferta retirada — Fuga en el calentador', ['El proveedor retiró la oferta']],
        'en' => ['Offer withdrawn — Fuga en el calentador', ['The provider withdrew the offer']],
      ],
      'service_request_offer_accepted_provider' => [
        'formatter' => 'myapi_mail_format_service_offer_accepted_provider', 'key' => NULL, 'params' => $service,
        'es' => ['Fuiste seleccionado — Fuga en el calentador', ['¡Fuiste seleccionado!', 'Tu oferta fue elegida']],
        'en' => ['You were selected — Fuga en el calentador', ['You were selected!', 'Your offer was chosen']],
      ],
      'service_request_offer_rejected_provider' => [
        'formatter' => 'myapi_mail_format_service_offer_rejected_provider', 'key' => NULL, 'params' => $service,
        'es' => ['Solicitud adjudicada — Fuga en el calentador', ['Ya se seleccionó un proveedor', 'Se seleccionó a otro proveedor']],
        'en' => ['Request awarded — Fuga en el calentador', ['A provider has already been selected', 'Another provider was selected']],
      ],
      'service_request_cancelled_provider' => [
        'formatter' => 'myapi_mail_format_service_request_cancelled_provider', 'key' => NULL, 'params' => $service,
        'es' => ['Solicitud cancelada — Fuga en el calentador', ['El residente canceló esta solicitud']],
        'en' => ['Request cancelled — Fuga en el calentador', ['The resident cancelled this service request.']],
      ],
      'service_request_rated_provider' => [
        'formatter' => 'myapi_mail_format_service_request_rated_provider', 'key' => NULL, 'params' => $service,
        'es' => ['Te calificaron — Fuga en el calentador', ['El residente calificó tu trabajo', '>Estrellas<']],
        'en' => ['You were rated — Fuga en el calentador', ['The resident rated your work', '>Stars<']],
      ],
      'service_request_rejected_resident' => [
        'formatter' => 'myapi_mail_format_service_request_rejected_resident', 'key' => NULL, 'params' => $service,
        'es' => ['El proveedor canceló tu solicitud — Fuga en el calentador', ['no puede tomar el trabajo', 'Puedes crear una nueva solicitud']],
        'en' => ['The provider cancelled your request — Fuga en el calentador', ['cannot take the job', 'You can create a new request']],
      ],
    ];
  }

  /**
   * The list above is the fourteen keys of the spec, no more and no fewer.
   */
  public function testTheUserMailListIsTheFourteenKeysOfTheSpec() {
    $this->assertCount(14, $this->userMails());
  }

  /**
   * EACH OF THE FOURTEEN KEYS IS WRITTEN IN ENGLISH WITH lang = en: subject,
   * sentences and labels, in a document that declares its language. The
   * Spanish sentences of the same mail are not in it.
   */
  public function testEveryUserMailIsWrittenInEnglishWhenAskedTo() {
    foreach ($this->userMails() as $key => $mail) {
      $message = $this->format($mail['formatter'], ['lang' => 'en'] + $mail['params'], $mail['key']);
      $body = $this->body($message);

      $this->assertSame($mail['en'][0], $message['subject'], $key);
      $this->assertStringStartsWith('<!DOCTYPE html><html lang="en">', $body, $key);
      foreach ($mail['en'][1] as $fragment) {
        $this->assertStringContainsString($fragment, $body, $key . ': ' . $fragment);
      }
      foreach ($mail['es'][1] as $fragment) {
        $this->assertStringNotContainsString($fragment, $body, $key . ' still carries: ' . $fragment);
      }
      $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type'], $key);
    }
  }

  /**
   * WITH lang = es, AND WITHOUT lang AT ALL, THE MAIL IS THE SPANISH ONE —
   * and the two are the very same message. An item enqueued before SPEC 154
   * carries no 'lang' and must render what it would have rendered then.
   */
  public function testEveryUserMailIsSpanishByDefault() {
    foreach ($this->userMails() as $key => $mail) {
      $without = $this->format($mail['formatter'], $mail['params'], $mail['key']);
      $spanish = $this->format($mail['formatter'], ['lang' => 'es'] + $mail['params'], $mail['key']);
      $body = $this->body($without);

      $this->assertSame($without, $spanish, $key);
      $this->assertSame($mail['es'][0], $without['subject'], $key);
      $this->assertStringStartsWith('<!DOCTYPE html><html lang="es">', $body, $key);
      foreach ($mail['es'][1] as $fragment) {
        $this->assertStringContainsString($fragment, $body, $key . ': ' . $fragment);
      }
    }
  }

  /**
   * An unsupported or malformed 'lang' is Spanish, never a mail of raw
   * catalogue keys.
   */
  public function testAnUnsupportedLanguageFallsBackToSpanish() {
    foreach ($this->userMails() as $key => $mail) {
      $spanish = $this->format($mail['formatter'], $mail['params'], $mail['key']);

      foreach (['fr', '', NULL, 'EN', ['en']] as $lang) {
        $message = $this->format($mail['formatter'], ['lang' => $lang] + $mail['params'], $mail['key']);

        $this->assertSame($spanish['subject'], $message['subject'], $key . ' ' . json_encode($lang));
        $this->assertSame($spanish['body'], $message['body'], $key . ' ' . json_encode($lang));
      }
    }
  }

  /**
   * No mail, in either language, leaks a catalogue key or a placeholder the
   * template forgot to fill.
   */
  public function testNoUserMailLeaksAKeyOrAPlaceholder() {
    foreach ($this->userMails() as $key => $mail) {
      foreach (['es', 'en'] as $lang) {
        $message = $this->format($mail['formatter'], ['lang' => $lang] + $mail['params'], $mail['key']);
        $text = $message['subject'] . ' ' . strip_tags($this->body($message));

        $this->assertDoesNotMatchRegularExpression('/_mail_|mail_label_|mail_greeting|service_label_|_label_/', $text, $key . ' ' . $lang);
        $this->assertDoesNotMatchRegularExpression('/@(name|nid|area|date|type|noun|subject|title)\b/', $text, $key . ' ' . $lang);
      }
    }
  }

  /**
   * The English templates print the params as given, like the Spanish ones:
   * nothing is escaped twice, and the catalogue's own apostrophe is escaped
   * once.
   */
  public function testTheEnglishTemplatesDoNotEscapeTwice() {
    $mails = $this->userMails();

    $claim = $mails['claim_created_requester'];
    $body = $this->body($this->format($claim['formatter'], [
      'lang' => 'en', 'condominium' => 'Torre &amp; Cía', 'subject' => 'Fuga &lt;b&gt;grave&lt;/b&gt;',
    ] + $claim['params']));
    $this->assertStringContainsString('Torre &amp; Cía', $body);
    $this->assertStringNotContainsString('&amp;amp;', $body);
    $this->assertStringNotContainsString('<b>grave</b>', $body);

    $cancelled = $mails['reservation_cancelled_user'];
    $body = $this->body($this->format($cancelled['formatter'], ['lang' => 'en'] + $cancelled['params'], $cancelled['key']));
    $this->assertStringContainsString('your condominium&#039;s administration.', $body);
  }

  /**
   * The subject is plain text in English too: an escaped value is decoded
   * back.
   */
  public function testTheEnglishSubjectIsDecoded() {
    $mail = $this->userMails()['service_request_provider'];
    $message = $this->format($mail['formatter'], ['lang' => 'en', 'title' => 'Baño A&amp;B'] + $mail['params']);

    $this->assertSame('New service request — Baño A&B', $message['subject']);
  }

  /**
   * The two variants that share a key have their own English: the direct
   * request to a provider and the direct award to a resident.
   */
  public function testTheDirectVariantsAreTranslatedToo() {
    $mails = $this->userMails();

    $provider = $mails['service_request_provider'];
    $message = $this->format($provider['formatter'], ['lang' => 'en', 'is_direct' => TRUE] + $provider['params']);
    $this->assertSame('New direct request — Fuga en el calentador', $message['subject']);
    $this->assertStringContainsString('assigned it directly to you.', $this->body($message));

    $offer = $mails['service_request_offer_resident'];
    $message = $this->format($offer['formatter'], ['lang' => 'en', 'direct_award' => TRUE] + $offer['params']);
    $this->assertSame('Your provider took the job — Fuga en el calentador', $message['subject']);
    $this->assertStringContainsString('Your request is now awarded.', $this->body($message));
  }

  /**
   * AN '*_admin' KEY IGNORES lang: the back office is in Spanish, and the
   * mail it gets with lang = en is byte for byte the one it gets without.
   */
  public function testTheAdminMailsIgnoreTheLanguage() {
    $claim = $this->claimParams([
      'visibility' => 'Pública', 'requester' => 'Pablo', 'email' => 'p@example.com',
      'node_url' => 'https://x/node/500', 'date' => '15/06/2026 10:30', 'comment' => 'Listo',
    ]);
    $reservation = [
      'nid' => 800, 'user' => 'Pablo (pcordero)', 'email' => 'p@example.com', 'unit' => 'A-101',
      'area' => 'Piscina', 'condominium' => 'Torre', 'date' => '15/06/2026', 'schedule' => '10:00 – 11:30',
      'duration' => '1h 30min', 'status' => 'Confirmada', 'created' => '14/06/2026 09:00',
      'node_url' => 'https://x/node/800', 'cancelled_by' => 'Usuario', 'cancel_reason' => '',
    ];

    $admin = [
      'claim_created_admin'         => ['myapi_mail_format_claim_created_admin', $claim, NULL],
      'claim_closed_admin'          => ['myapi_mail_format_claim_closed_admin', $claim, NULL],
      'reservation_created_admin'   => ['myapi_mail_format_reservation_admin', $reservation, 'reservation_created_admin'],
      'reservation_cancelled_admin' => ['myapi_mail_format_reservation_admin', $reservation, 'reservation_cancelled_admin'],
    ];

    foreach ($admin as $key => list($formatter, $params, $mail_key)) {
      $without = $this->format($formatter, $params, $mail_key);
      $english = $this->format($formatter, ['lang' => 'en'] + $params, $mail_key);

      $this->assertSame($without, $english, $key);
      $this->assertStringContainsString('<html lang="es">', $this->body($english), $key);
    }
  }

}
