<?php

/**
 * @file
 * Internationalization helpers for the myapi module.
 *
 * Resolves the request language from a 'lang' query parameter, falling back to
 * the Accept-Language header, then to the authenticated user's own language
 * (SPEC 141), and translates system messages (errors and optional success
 * messages) through a small in-code catalogue. Only 'es' and 'en' are
 * supported; 'es' is the default.
 */

/**
 * Tells whether a language code is one the API speaks: 'es' or 'en'.
 *
 * The one place that list is written (SPEC 141). The request resolution, the
 * user's registered language, users.language in the "user" object and the
 * validation of PUT /api/v1/users/me all ask here, so adding a language is a
 * catalogue plus this line.
 *
 * @param mixed $lang
 *   Candidate code. Compared strictly: 'EN', 'en-US' or NULL are not codes.
 *
 * @return bool
 */
function myapi_lang_is_supported($lang) {
  return in_array($lang, ['es', 'en'], TRUE);
}

/**
 * The per-request language state shared by the two functions below.
 *
 * One static behind a reference instead of a static in each function, because
 * they have to see the same values: myapi_set_user_lang() forgets the language
 * myapi_get_lang() already resolved, and the middleware may run after
 * something resolved it (a function static could not be reset from outside).
 *
 * @return array
 *   ['resolved' => string|NULL, 'user' => string|NULL], by reference.
 */
function &_myapi_lang_state() {
  static $state = ['resolved' => NULL, 'user' => NULL];
  return $state;
}

/**
 * Resolves the request language.
 *
 * In this order (SPEC 141):
 *   1. A 'lang' query parameter, 'es' or 'en' (its first two characters,
 *      case-insensitive). It lets the password/reset web page keep rendering
 *      in whatever language its email link was generated in (see
 *      myapi_auth_password_forgot()), regardless of the browser's own header.
 *   2. Accept-Language, when its first two characters are 'es' or 'en'.
 *   3. The authenticated user's users.language, as registered by
 *      myapi_set_user_lang() once the request passed the access-token
 *      middleware. A request that never authenticated (a 401, a public
 *      endpoint) has no user language and skips this level.
 *   4. 'es'.
 *
 * The user's language goes AFTER the header (decision 14): no endpoint changes
 * behaviour for a client that already sends Accept-Language. The result is
 * memoised, so one response cannot be split between two languages; only
 * myapi_set_user_lang() makes it resolve again.
 *
 * @return string  Either 'es' or 'en'.
 */
function myapi_get_lang() {
  $state = &_myapi_lang_state();

  if ($state['resolved'] !== NULL) {
    return $state['resolved'];
  }

  if (isset($_GET['lang']) && is_string($_GET['lang'])) {
    $candidate = strtolower(substr($_GET['lang'], 0, 2));
    if (myapi_lang_is_supported($candidate)) {
      return $state['resolved'] = $candidate;
    }
  }

  $header = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE'])
    ? $_SERVER['HTTP_ACCEPT_LANGUAGE']
    : '';
  $candidate = strtolower(substr($header, 0, 2));
  if (myapi_lang_is_supported($candidate)) {
    return $state['resolved'] = $candidate;
  }

  if ($state['user'] !== NULL) {
    return $state['resolved'] = $state['user'];
  }

  return $state['resolved'] = 'es';
}

/**
 * Registers the authenticated user's language for this request (SPEC 141).
 *
 * Called by myapi_auth_require_access_token() once the token and the account
 * are valid, and again by PUT /api/v1/users/me after it saves a new language,
 * so that response is already in the language that results from the new
 * value. Forgets the memoised answer of myapi_get_lang() in both cases: an
 * error resolved before the middleware ran must not pin the language of the
 * rest of the request.
 *
 * @param string|null $lang
 *   'es' or 'en'; anything else (NULL included) means "no user language".
 */
function myapi_set_user_lang($lang) {
  $state = &_myapi_lang_state();
  $state['user'] = myapi_lang_is_supported($lang) ? $lang : NULL;
  $state['resolved'] = NULL;
}

/**
 * Translates a catalogue key into the resolved (or given) language.
 *
 * Looks up $key in the in-code catalogue for the target language and applies
 * the @placeholder replacements with strtr(). When the key does not exist in
 * the catalogue, the key itself is returned as a safe fallback so the response
 * never breaks (and missing keys are easy to spot in tests).
 *
 * @param string $key           Stable catalogue key (English, snake_case).
 * @param array  $replacements  Placeholder map, e.g. ['@field' => 'username'].
 * @param string $lang          Target language; defaults to myapi_get_lang().
 *
 * @return string  Translated, placeholder-substituted message.
 */
function myapi_t($key, $replacements = [], $lang = NULL) {
  if ($lang === NULL) {
    $lang = myapi_get_lang();
  }

  $catalogue = [
    'en' => [
      'invalid_credentials'    => 'Invalid username or password.',
      'invalid_token'          => 'Invalid token.',
      'unauthorized'           => 'Unauthorized.',
      'token_expired'          => 'Token has expired.',
      'user_not_found'         => 'User not found.',
      'logout_success'         => 'Logged out successfully.',
      'missing_authorization'  => 'No access token provided.',
      'missing_token'          => 'Token is required.',
      'unit_access_denied'  => 'You do not have access to this unit.',
      'condominium_access_denied' => 'You do not have access to this condominium.',
      'method_not_allowed'  => 'Method not allowed.',
      'missing_field'       => 'Missing required field: @field',
      'invalid_field'       => 'Invalid or missing field: @field',
      'field_too_long'      => 'Field too long: @field',
      'server_error'        => 'Internal server error.',
      'too_many_attempts'   => 'Too many attempts. Please try again later.',
      'field_too_short'     => 'Field too short: @field',
      'invalid_amount'         => 'The amount must be a number greater than zero.',
      'invalid_payment_method' => 'Invalid payment method.',
      'invalid_bank'           => 'Invalid bank.',
      'invalid_date'           => 'Invalid payment date.',
      'duplicate_reference'    => 'A payment with this reference already exists for this unit.',
      'invalid_file'           => 'Invalid file. Allowed: PDF, JPG, JPEG or PNG up to 5 MB.',
      'invalid_file_type'      => 'The file content does not match an allowed type.',
      'payment_created'        => 'Payment registered successfully.',
      'payment_not_found'      => 'Payment not found.',
      'payment_not_pending'    => 'Only a payment pending verification can be cancelled.',
      'payment_cancelled'      => 'Payment cancelled successfully.',
      'receipt_not_found'      => 'This payment has no receipt available.',
      'receipt_not_ready'      => 'The payment receipt is not ready yet. Try again in a few minutes.',
      'profile_updated'        => 'Profile updated successfully.',
      'billing_data_created'   => 'Billing data saved.',
      'billing_data_updated'   => 'Billing data updated.',
      'billing_data_not_found' => 'Billing data not found.',
      'billing_data_deleted'   => 'Billing data deleted.',
      'dni_already_in_use'     => 'This ID number is already registered to another user.',
      'password_reset_requested'          => 'If the account exists, an email with instructions was sent.',
      'password_reset_success'            => 'Password updated successfully.',
      'password_reset_email_subject'      => 'Reset your password',
      'password_reset_email_greeting'     => 'Hi @name,',
      'password_reset_email_intro'        => 'We received a request to reset your CrespCord account password. Click the button below to continue.',
      'password_reset_email_expiry'       => 'This link expires in @minutes minutes. If you did not request this, you can ignore this email.',
      'password_reset_email_signoff'      => 'Best regards,<br>CrespCord Team',
      'password_reset_page_title'             => 'Reset your password',
      'password_reset_page_new_password_label' => 'New password',
      'password_reset_page_submit_button'      => 'Reset password',
      'password_reset_page_success'            => 'Your password has been updated. You can now log in from the app.',
      'password_reset_page_subtitle'           => 'Create a new password for your CrespCord account. It must be different from your previous ones.',
      'password_reset_page_confirm_label'      => 'Confirm password',
      'password_reset_page_req_length'         => 'At least 8 characters',
      'password_reset_page_req_upper'          => 'One uppercase letter',
      'password_reset_page_req_number'         => 'One number',
      'password_reset_page_req_symbol'         => 'One symbol',
      'notification_not_found'    => 'Notification not found.',
      'notification_marked_read'  => 'Notification marked as read.',
      'notifications_marked_read' => 'Notifications marked as read.',
      'reservation_role_not_allowed'  => 'You are not allowed to reserve this area with your current role.',
      'area_not_active'               => 'This area is not currently available for reservations.',
      'area_not_found'                => 'Area not found.',
      'reservation_outside_hours'     => "The requested time is outside the area's opening hours.",
      'reservation_crosses_midnight'  => 'This reservation would cross midnight but the area closes the same day.',
      'reservation_duration_exceeded' => "The requested duration exceeds the area's maximum allowed duration.",
      'reservation_overlap'           => 'This time slot overlaps with an existing reservation.',
      'area_capacity_full'            => 'This area has reached its reservation capacity for that time slot.',
      'reservation_already_active'    => 'This unit already has an active reservation for this area.',
      'insufficient_balance'          => 'You cannot make a reservation while you have an outstanding balance.',
      'reservation_created'           => 'Reservation created successfully.',
      'reservation_not_found'              => 'Reservation not found.',
      'reservation_forbidden'              => 'You are not allowed to cancel this reservation.',
      'reservation_not_confirmed'          => 'Only a confirmed reservation can be cancelled.',
      'reservation_cancel_window_expired'  => 'The cancellation window for this reservation has expired.',
      'reservation_cancelled'              => 'Reservation cancelled successfully.',
      'claim_not_found'                    => 'Claim not found.',
      'claim_created'                      => 'Claim created successfully.',
      'claim_updated'                      => 'Claim updated successfully.',
      'claim_edit_denied'                  => 'Only the requester can modify this claim.',
      'claim_not_editable'                 => 'This claim can no longer be modified because its status changed.',
      'claim_closed'                       => 'Claim closed successfully.',
      'claim_close_denied'                 => 'Only the requester can close this claim.',
      'claim_not_closable'                 => 'This claim can no longer be closed because its status changed.',
      'claim_too_many_images'              => 'Maximum 5 images per claim.',
      'claim_invalid_image'                => 'Invalid image. Allowed: JPG, JPEG or PNG up to 5 MB.',
      'claim_invalid_attachment'           => 'Invalid attachment. Allowed: PDF, DOC, DOCX, XLS or XLSX up to 5 MB.',
      'file_not_found'                     => 'File not found.',
      // SPEC 82. A key of its own and not a reuse of claim_not_found: they are
      // different messages for the end user, and the catalogue does not share
      // keys between resources. file_not_found IS reused, because "the file is
      // not there" reads the same for a claim and for a gallery.
      'provider_not_found'                 => 'Provider not found.',
      // SPEC 89. The two GENERIC keys of this catalogue, and the exception to
      // the per-resource rule right above: the spec names them 'not_found' and
      // 'forbidden' in its response tables and in its acceptance criteria, and
      // error_code is a contract the app branches on. The service request
      // detail is also the first endpoint where the two mean strictly different
      // things — 404 "it does not exist or is unpublished" versus 403 "it
      // exists and you may not read it" — and that distinction is the message,
      // whatever resource it is about.
      'not_found'                          => 'Not found.',
      'forbidden'                          => 'You do not have access to this resource.',
      // SPEC 90.
      'service_request_created'            => 'Service request created successfully.',
      'service_request_too_many_images'    => 'Maximum 5 images per service request.',
      'service_request_invalid_image'      => 'Invalid image. Allowed: JPG, JPEG or PNG up to 5 MB.',
      'service_request_invalid_attachment' => 'Invalid attachment. Allowed: PDF, DOC, DOCX, XLS or XLSX up to 5 MB.',
      'service_request_too_many_attachments' => 'Only one attachment per service request.',
      'provider_not_eligible'              => 'The selected provider cannot receive this request.',
      // SPEC 95.
      'service_request_not_found'          => 'Service request not found.',
      'service_request_forbidden'          => 'You do not have permission on this service request.',
      'service_request_not_cancellable'    => 'This service request can no longer be cancelled.',
      'service_request_cancelled'          => 'Service request cancelled successfully.',
      // SPEC 96.
      'service_request_updated'            => 'Service request updated successfully.',
      'service_request_not_editable'       => 'This service request can no longer be edited.',
      // SPEC 97. A key of its own instead of reusing the generic 'forbidden':
      // the 403 of GET /api/v1/providers/mine has a single, actionable cause
      // (ask the operator for the provider role), and error_code exists so the
      // app can tell it apart without reading the message text.
      'provider_role_required'             => 'Your account does not have the provider role.',
      // SPEC 100. Twelve keys and not one reuse: every 403 and every 409 of
      // POST /api/v1/service-requests/%/offers has a DIFFERENT thing the
      // provider can do about it — pick another company, renew the licence,
      // look at another request — and error_code exists so the app can tell
      // them apart without reading the message text. The four generic keys the
      // endpoint does reuse (missing_field, invalid_field, method_not_allowed,
      // service_request_not_found) are above, unchanged.
      'service_offer_created'              => 'Offer sent successfully.',
      'service_offer_provider_not_owned'   => 'The selected provider does not belong to your account.',
      'service_offer_provider_not_active'  => 'Your provider is not active. Check the licence expiry date.',
      'service_offer_own_request'          => 'You cannot bid on your own request.',
      'service_request_not_offerable'      => 'This request no longer accepts offers.',
      'service_offer_category_mismatch'    => "Your provider does not serve this request's category.",
      'service_offer_already_sent'         => 'You already have an active offer on this request.',
      'service_offer_amount_required'      => 'An amount is required for this price type.',
      'service_offer_amount_not_allowed'   => 'An on-site quote carries no amount.',
      'service_offer_tax_without_amount'   => 'Tax inclusion cannot be stated without an amount.',
      'service_offer_duration_incomplete'  => 'Provide both the duration and its unit, or neither.',
      // SPEC 105. Two verbs on an offer that already exists, and FOUR keys and
      // not two: the two 409s say the same rule with different words because
      // the provider can do a different thing about each one — an offer that
      // can no longer be edited may still be withdrawn, and that asymmetry is
      // the whole of decision 9. Everything else this spec answers is reused
      // above, unchanged.
      'service_offer_updated'              => 'Offer updated successfully.',
      'service_offer_withdrawn'            => 'Offer withdrawn successfully.',
      'service_offer_not_editable'         => 'This offer can no longer be edited.',
      'service_offer_not_withdrawable'     => 'This offer can no longer be withdrawn.',
      // SPEC 106. Awarding an offer, and FOUR keys: one success and three
      // distinct refusals, because the resident can do a different thing about
      // each — an offer that is no longer acceptable means picking another one,
      // a request that can no longer be awarded means the round is over, and a
      // lapsed quote means asking the provider for a fresh one. Everything else
      // this endpoint answers — not_found, missing_authorization, invalid_token,
      // method_not_allowed, service_request_forbidden and
      // service_offer_provider_not_active — is reused above, unchanged.
      'service_offer_accepted'             => 'Offer awarded successfully.',
      'service_offer_not_acceptable'       => 'This offer can no longer be accepted.',
      'service_offer_expired'              => 'This offer has expired.',
      'service_request_not_assignable'     => 'This request can no longer be awarded.',
      // SPEC 108. Closing a request, and THREE keys: one success and two
      // refusals. not_closable is its own key and not a reuse of
      // not_cancellable because the resident is told a different thing — a
      // request that cannot be closed may still be cancellable, and the other
      // way round. provider_missing only ever reaches a corrupt node: every
      // direct is born with an assigned provider and every assigned one gets
      // it when the offer is awarded. Everything else this endpoint answers —
      // missing_field, invalid_field, field_too_long, service_request_not_found,
      // service_request_forbidden, missing_authorization, invalid_token and
      // method_not_allowed — is reused above, unchanged.
      'service_request_closed'             => 'Service request closed successfully.',
      'service_request_not_closable'       => 'This service request can no longer be closed.',
      'service_request_provider_missing'   => 'This service request has no assigned provider and cannot be rated.',
      // SPEC 121 — the awarded provider of a 'direct' hands the job back. TWO
      // keys and no more: not_rejectable is its own 409 and never
      // not_cancellable, because the two answer different questions to
      // different people — a resident is told their request can no longer be
      // cancelled, a provider that this job can no longer be handed back, and
      // the request that admits one may refuse the other. Everything else this
      // endpoint answers — missing_field, invalid_field, field_too_long,
      // service_request_not_found, service_request_forbidden,
      // provider_role_required, missing_authorization, invalid_token and
      // method_not_allowed — is reused above, unchanged.
      'service_request_rejected'           => 'Service request rejected successfully.',
      'service_request_not_rejectable'     => 'This service request can no longer be rejected.',
      // SPEC 115 — the chat credential. Neither key tells the client WHAT is
      // wrong: whether it is the private key, the client_email or the OpenSSL
      // extension goes to watchdog and nowhere else.
      //
      // not_configured is a 503 and not a 500 on purpose: a deployment whose
      // settings.php has no credential is not broken, it is NOT SET UP.
      // token_failed is a key of its own rather than a reused server_error
      // because the app can do something different with it — retry the chat
      // without dropping the session — the same criterion SPEC 105 and SPEC 106
      // used for not collapsing error_codes. Everything else this endpoint
      // answers — method_not_allowed, too_many_attempts, missing_authorization
      // and invalid_token — is reused above, unchanged.
      'chat_not_configured'                => 'Chat is not available right now.',
      'chat_token_failed'                  => 'Could not start the chat. Please try again.',
      // SPEC 127 — the two ways the bot can get the `phone` query parameter
      // wrong. They are separate keys because the caller is n8n, not a person:
      // missing_phone means the flow forgot to send the parameter at all, and
      // invalid_phone means it sent something that is not a phone number. One
      // is a bug in the workflow wiring and the other is bad data reaching it,
      // and collapsing both into invalid_field would hide which.
      'missing_phone'                      => 'The phone parameter is required.',
      'invalid_phone'                      => 'The phone number is not valid.',
      // SPEC 128 — the four ways the bot can get the unit search parameters
      // wrong. Same criterion as the SPEC 127 pair above: the caller is n8n,
      // so missing_* means the flow forgot to send the parameter and invalid_*
      // means it sent something too short to search with. All four are bugs in
      // the workflow, never a message a resident reads over WhatsApp, so the
      // Spanish wording targets whoever debugs the flow.
      'missing_condominium'                => 'The condominium parameter is required.',
      'missing_unit'                       => 'The unit parameter is required.',
      'invalid_condominium'                => 'The condominium search term is too short.',
      'invalid_unit'                       => 'The unit search term is too short.',
      // SPEC 130 — the two failures the bot's payment endpoint answers that
      // nothing else in the module does. Same criterion as the eight keys
      // above: the reader is whoever debugs the n8n flow, never a resident.
      //
      // invalid_payload covers every way the `payload` part can fail to be a
      // reading — absent, empty, over 64 KB, malformed JSON, or JSON that is
      // not an object. They are ONE error on purpose: from n8n's side the
      // remedy is identical, and four codes would buy four branches nobody
      // would write. Which of the five it was is a question for the request,
      // not for the error catalogue.
      //
      // missing_file is its own key and not invalid_file, which already exists
      // and means "a file came and it is not acceptable". Here no file came at
      // all, and the difference is the whole diagnosis: one says the receipt
      // is a .exe, the other that the flow never attached the image.
      'invalid_payload'                    => 'The payload field is missing or is not a valid JSON object.',
      'missing_file'                       => 'The receipt file is required.',
      // SPEC 140 — the payment receipt e-mail and push. Not API errors: they
      // are the texts a resident reads when the receipt PDF is ready. The mail
      // picks the payer's users.language; the push carries both and OneSignal
      // picks by the language of the OneSignal user (one per user in SDK v5). @number is always the 6-digit padded receipt number
      // and @code is {condominium_nid}-{number}, never the security code.
      'payment_receipt_push_title'           => 'Receipt No. @number generated',
      'payment_receipt_push_body'            => 'Your payment receipt (Ref. @ref) is now available. Code: @code.',
      'payment_receipt_mail_subject'         => 'Payment receipt No. @number',
      'payment_receipt_mail_heading'         => 'Your payment receipt',
      'payment_receipt_mail_intro'           => 'Hello @name, please find attached the receipt for your payment at @condominium.',
      'payment_receipt_mail_intro_anonymous' => 'Hello, please find attached the receipt for your payment at @condominium.',
      'payment_receipt_mail_footer'          => 'Keep this document as proof of your payment.',
      'payment_receipt_mail_label_reference' => 'Reference',
      'payment_receipt_mail_label_amount'    => 'Amount',
      'payment_receipt_mail_label_date'      => 'Payment date',
      'payment_receipt_mail_label_code'      => 'Code',
      // SPEC 154 — texts of the push and of the inbox row, written in both
      // languages by the server. <type>_push_title / <type>_push_body follow
      // payment_receipt_push_*; notification_label_* are the loose labels a
      // push line and a mail row share.
      'notification_label_reason'    => 'Reason',
      'notification_label_reference' => 'Reference',
      'payment_approved_push_title'  => 'Payment approved — Ref. @ref',
      'payment_approved_push_body'   => "Your payment of @amount has been approved.\n@reference_label: @ref\nThank you.",
      'payment_cancelled_push_title' => 'Payment cancelled — Ref. @ref',
      'payment_cancelled_push_body'  => 'Your payment of @amount has been cancelled.',
      'receipt_sent_push_title'      => 'New fee issued',
      'receipt_sent_push_body'       => "New fee recorded for @unit\nTotal amount: @amount",
      'extra_fee_sent_push_title'    => 'New extra fee issued',
      'extra_fee_sent_push_body'     => "New extra fee recorded for @unit\nTotal amount: @amount",
      'reservation_created_push_title'          => 'Reservation created',
      'reservation_created_push_body'           => 'Your reservation of the area "@area" has been confirmed.',
      'reservation_created_push_body_no_area'   => 'Your reservation has been confirmed.',
      'reservation_cancelled_push_title'        => 'Reservation cancelled',
      'reservation_cancelled_push_body'         => 'Your reservation of the area "@area" has been cancelled by an operator.',
      'reservation_cancelled_push_body_no_area' => 'Your reservation has been cancelled by an operator.',
      'reservation_label_date'                  => 'Date',
      'reservation_label_schedule'              => 'Time',
      'reservation_next_day_marker'             => '(+1 day)',
      'claim_noun_claim'                                      => 'claim',
      'claim_noun_requirement'                                => 'request',
      'claim_label_claim'                                     => 'Claim',
      'claim_label_requirement'                               => 'Request',
      'claim_status_received'                                 => 'Received',
      'claim_status_in_progress'                              => 'In progress',
      'claim_status_resolved'                                 => 'Resolved',
      'claim_status_closed'                                   => 'Closed',
      'claim_visibility_public'                               => 'Public',
      'claim_visibility_private'                              => 'Private',
      'claim_attachment_one_image'                            => '1 image',
      'claim_attachment_images'                               => '@number images',
      'claim_attachment_one_document'                         => '1 document',
      'claim_created_push_title'                              => '@type received',
      'claim_created_push_body_received'                      => 'Received on @date',
      'claim_published_push_title'                            => 'New @noun in your condominium',
      'claim_published_push_body_published'                   => 'Published on @date',
      'claim_transaction_created_push_title'                  => 'Your @noun moved to "@status"',
      'claim_transaction_created_push_title_reply'            => 'New reply on your @noun',
      'claim_transaction_created_push_title_update'           => 'Update on your @noun',
      'claim_transaction_created_push_title_neighbour_reply'  => 'New reply on a @noun in your condominium',
      'claim_transaction_created_push_title_neighbour_update' => 'Update on a @noun in your condominium',
      'claim_transaction_created_push_body_status'            => 'Status: @status',
      'claim_transaction_created_push_body_status_date'       => 'Status: @status · @date',
      'service_label_provider'                   => 'Provider',
      'service_label_category'                   => 'Category',
      'service_label_condominium'                => 'Condominium',
      'service_label_start'                      => 'Start',
      'service_label_amount'                     => 'Amount',
      'service_request_open_push_title'          => 'New service request',
      'service_request_direct_push_title'        => 'New direct request for you',
      'service_offer_received_push_title'        => 'New offer received',
      'service_offer_received_push_title_direct' => 'Your provider took the job',
      'service_offer_received_push_body_direct'  => 'The provider sent their quote and took the job.',
      'service_offer_withdrawn_push_title'       => 'Offer withdrawn',
      'service_offer_accepted_push_title'        => 'You were selected!',
      'service_offer_rejected_push_title'        => 'A provider has already been selected',
      'service_request_cancelled_push_title'     => 'Request cancelled',
      'service_request_rated_push_title'         => 'You were rated!',
      'service_request_rated_push_body_star'     => '@stars star',
      'service_request_rated_push_body_stars'    => '@stars stars',
      'service_request_rejected_push_title'      => 'The provider cancelled your request',
      'chat_message_push_title'        => 'New message from @sender',
      'chat_message_push_body_request' => 'Request: @title',
      // SPEC 154 — the fourteen emails addressed to a resident or a provider:
      // <mail key>_mail_subject / _intro / _heading / _footer, plus the labels
      // and the sentences several of them share (mail_*, service_mail_*).
      'mail_greeting'                                         => 'Hello',
      'mail_greeting_name'                                    => 'Hello @name',
      'mail_label_subject'                                    => 'Subject',
      'mail_label_area'                                       => 'Area',
      'mail_label_unit'                                       => 'Unit',
      'mail_label_duration'                                   => 'Duration',
      'mail_label_type'                                       => 'Type',
      'mail_label_status'                                     => 'Status',
      'mail_label_received_on'                                => 'Received on',
      'mail_label_description'                                => 'Description',
      'mail_label_comment'                                    => 'Comment',
      'mail_label_start_date'                                 => 'Start date',
      'mail_label_stars'                                      => 'Stars',
      'reservation_created_user_mail_subject'                 => 'Reservation confirmed — @area, @date',
      'reservation_created_user_mail_title'                   => 'Reservation confirmed',
      'reservation_created_user_mail_intro'                   => 'Your reservation has been confirmed.',
      'reservation_cancelled_user_mail_subject'               => 'Reservation cancelled — @area, @date',
      'reservation_cancelled_user_mail_title'                 => 'Reservation cancelled',
      'reservation_cancelled_user_mail_intro'                 => 'Your reservation has been cancelled by an operator.',
      'reservation_cancelled_user_mail_footer'                => "If you think this is a mistake, contact your condominium's administration.",
      'reservation_user_mail_footer'                          => 'Reservation #@nid',
      'claim_created_requester_mail_subject'                  => '@type received — @subject',
      'claim_created_requester_mail_intro'                    => 'We have received your @noun. The administration will review it and we will notify you of any update.',
      'claim_published_neighbour_mail_subject'                => 'New @noun in your condominium — @subject',
      'claim_published_neighbour_mail_intro'                  => 'A new @noun was published in your condominium.',
      'claim_transaction_requester_mail_subject'              => 'Update on your @noun — @subject',
      'claim_transaction_requester_mail_intro'                => 'Your @noun has an update.',
      'claim_transaction_neighbour_mail_subject'              => 'Update on a @noun in your condominium — @subject',
      'claim_transaction_neighbour_mail_intro'                => 'A @noun in your condominium has an update.',
      'service_mail_title'                                    => 'Request #@nid',
      'service_mail_footer_review'                            => 'Check the request in the app.',
      'service_mail_footer_button'                            => 'You can see the full details from the button below.',
      'service_mail_button_view'                              => 'View request',
      'service_request_provider_mail_heading'                 => 'New service request',
      'service_request_provider_mail_heading_direct'          => 'New direct request',
      'service_request_provider_mail_intro'                   => 'A resident created a service request in one of your categories.',
      'service_request_provider_mail_intro_direct'            => 'A resident created a service request and assigned it directly to you.',
      'service_request_offer_resident_mail_subject'           => 'New offer received',
      'service_request_offer_resident_mail_subject_direct'    => 'Your provider took the job',
      'service_request_offer_resident_mail_intro'             => 'You received a new offer for your service request.',
      'service_request_offer_resident_mail_intro_direct'      => 'The provider you chose sent their quote and took the job. Your request is now awarded.',
      'service_request_offer_withdrawn_resident_mail_subject' => 'Offer withdrawn',
      'service_request_offer_withdrawn_resident_mail_intro'   => 'The provider withdrew the offer they had sent for your service request.',
      'service_request_offer_accepted_provider_mail_subject'  => 'You were selected',
      'service_request_offer_accepted_provider_mail_heading'  => 'You were selected!',
      'service_request_offer_accepted_provider_mail_intro'    => 'Your offer was chosen for this service request.',
      'service_request_offer_rejected_provider_mail_subject'  => 'Request awarded',
      'service_request_offer_rejected_provider_mail_heading'  => 'A provider has already been selected',
      'service_request_offer_rejected_provider_mail_intro'    => 'Another provider was selected for this service request.',
      'service_request_cancelled_provider_mail_subject'       => 'Request cancelled',
      'service_request_cancelled_provider_mail_intro'         => 'The resident cancelled this service request.',
      'service_request_rated_provider_mail_subject'           => 'You were rated',
      'service_request_rated_provider_mail_intro'             => 'The resident rated your work on this service request.',
      'service_request_rejected_resident_mail_subject'        => 'The provider cancelled your request',
      'service_request_rejected_resident_mail_intro'          => 'The provider you had chosen cannot take the job, so your request was cancelled.',
      'service_request_rejected_resident_mail_footer'         => 'You can create a new request from the button below.',
      // SPEC 147 — the public receipt verification page (verificar/%). Not API
      // errors either: they are the texts of an HTML page opened by whoever
      // scans the QR of a receipt, usually a third party without the app.
      // receipt_verify_not_found is one text for four cases on purpose — a
      // malformed code, an unknown one and a pending or failed receipt answer
      // the same, so the page never reveals whether a code exists.
      'receipt_verify_title'              => 'Receipt verification',
      'receipt_verify_valid'              => 'Valid receipt',
      'receipt_verify_voided'             => 'Voided receipt',
      'receipt_verify_superseded'         => 'Replaced by a more recent version',
      'receipt_verify_not_found'          => 'Receipt not found',
      'receipt_verify_too_many_attempts'  => 'Too many attempts. Please try again later.',
      'receipt_verify_label_number'       => 'Receipt No.',
      'receipt_verify_label_paid'         => 'Payment date',
      'receipt_verify_label_version'      => 'Version',
      'receipt_verify_label_issued'       => 'Issue date',
      'receipt_verify_label_amount'       => 'Amount',
      'receipt_verify_label_condominium'  => 'Condominium',
      'receipt_verify_form_label'         => 'Verify another receipt',
      'receipt_verify_form_label_code'    => 'Receipt code',
      'receipt_verify_form_submit'        => 'Verify',
    ],
    'es' => [
      'invalid_credentials'    => 'Usuario o contraseña incorrectos.',
      'invalid_token'          => 'Token inválido.',
      'unauthorized'           => 'No autorizado.',
      'token_expired'          => 'El token ha expirado.',
      'user_not_found'         => 'Usuario no encontrado.',
      'logout_success'         => 'Sesión cerrada correctamente.',
      'missing_authorization'  => 'No se proporcionó token de acceso.',
      'missing_token'          => 'Token requerido.',
      'unit_access_denied'  => 'No tienes acceso a esta unidad.',
      'condominium_access_denied' => 'No tienes acceso a este condominio.',
      'method_not_allowed'  => 'Método no permitido.',
      'missing_field'       => 'Falta el campo requerido: @field',
      'invalid_field'       => 'Campo inválido o ausente: @field',
      'field_too_long'      => 'Campo demasiado largo: @field',
      'server_error'        => 'Error interno del servidor.',
      'too_many_attempts'   => 'Demasiados intentos. Inténtalo de nuevo más tarde.',
      'field_too_short'     => 'Campo demasiado corto: @field',
      'invalid_amount'         => 'El valor debe ser un número mayor que cero.',
      'invalid_payment_method' => 'Forma de pago inválida.',
      'invalid_bank'           => 'Banco inválido.',
      'invalid_date'           => 'Fecha de pago inválida.',
      'duplicate_reference'    => 'Ya existe un pago con esta referencia para esta vivienda.',
      'invalid_file'           => 'Archivo inválido. Permitidos: PDF, JPG, JPEG o PNG hasta 5 MB.',
      'invalid_file_type'      => 'El contenido del archivo no corresponde a un tipo permitido.',
      'payment_created'        => 'Pago registrado correctamente.',
      'payment_not_found'      => 'Pago no encontrado.',
      'payment_not_pending'    => 'Solo se puede anular un pago pendiente de verificar.',
      'payment_cancelled'      => 'Pago anulado correctamente.',
      'receipt_not_found'      => 'Este pago no tiene un comprobante disponible.',
      'receipt_not_ready'      => 'El comprobante del pago aún no está listo. Inténtalo de nuevo en unos minutos.',
      'profile_updated'        => 'Perfil actualizado correctamente.',
      'billing_data_created'   => 'Datos de facturación guardados.',
      'billing_data_updated'   => 'Datos de facturación actualizados.',
      'billing_data_not_found' => 'Datos de facturación no encontrados.',
      'billing_data_deleted'   => 'Datos de facturación eliminados.',
      'dni_already_in_use'     => 'La cédula ya está registrada por otro usuario.',
      'password_reset_requested'          => 'Si la cuenta existe, se envió un correo con instrucciones.',
      'password_reset_success'            => 'Contraseña actualizada correctamente.',
      'password_reset_email_subject'      => 'Restablece tu contraseña',
      'password_reset_email_greeting'     => 'Hola @name,',
      'password_reset_email_intro'        => 'Recibimos una solicitud para restablecer la contraseña de tu cuenta de CrespCord. Haz clic en el botón para continuar.',
      'password_reset_email_expiry'       => 'Este enlace expira en @minutes minutos. Si no solicitaste este cambio, puedes ignorar este correo.',
      'password_reset_email_signoff'      => 'Saludos,<br>Grupo CrespCord',
      'password_reset_page_title'             => 'Restablece tu contraseña',
      'password_reset_page_new_password_label' => 'Nueva contraseña',
      'password_reset_page_submit_button'      => 'Restablecer contraseña',
      'password_reset_page_success'            => 'Tu contraseña fue actualizada. Ya puedes iniciar sesión desde la app.',
      'password_reset_page_subtitle'           => 'Crea una nueva contraseña para tu cuenta de CrespCord. Debe ser distinta a las anteriores.',
      'password_reset_page_confirm_label'      => 'Confirmar contraseña',
      'password_reset_page_req_length'         => 'Al menos 8 caracteres',
      'password_reset_page_req_upper'          => 'Una letra mayúscula',
      'password_reset_page_req_number'         => 'Un número',
      'password_reset_page_req_symbol'         => 'Un símbolo',
      'notification_not_found'    => 'La notificación no existe.',
      'notification_marked_read'  => 'Notificación marcada como leída.',
      'notifications_marked_read' => 'Notificaciones marcadas como leídas.',
      'reservation_role_not_allowed'  => 'No tienes permitido reservar esta área con tu rol actual.',
      'area_not_active'               => 'Esta área no está disponible actualmente para reservas.',
      'area_not_found'                => 'Área no encontrada.',
      'reservation_outside_hours'     => 'El horario solicitado está fuera del horario de atención del área.',
      'reservation_crosses_midnight'  => 'Esta reserva cruzaría la medianoche y el área cierra el mismo día.',
      'reservation_duration_exceeded' => 'La duración solicitada excede la duración máxima permitida para el área.',
      'reservation_overlap'           => 'Este horario se cruza con una reserva existente.',
      'area_capacity_full'            => 'El área ya alcanzó su cupo de reservas para ese horario.',
      'reservation_already_active'    => 'Esta unidad ya tiene una reserva activa para esta área.',
      'insufficient_balance'          => 'No puedes hacer una reserva mientras tengas saldo pendiente.',
      'reservation_created'           => 'Reserva creada correctamente.',
      'reservation_not_found'              => 'Reserva no encontrada.',
      'reservation_forbidden'              => 'No tienes permitido cancelar esta reserva.',
      'reservation_not_confirmed'          => 'Solo se puede cancelar una reserva confirmada.',
      'reservation_cancel_window_expired'  => 'La ventana de cancelación de esta reserva ya expiró.',
      'reservation_cancelled'              => 'Reserva cancelada correctamente.',
      'claim_not_found'                    => 'Reclamo no encontrado.',
      'claim_created'                      => 'Reclamo creado correctamente.',
      'claim_updated'                      => 'Reclamo actualizado correctamente.',
      'claim_edit_denied'                  => 'Solo el solicitante puede modificar este reclamo.',
      'claim_not_editable'                 => 'Este reclamo ya no se puede modificar porque su estado cambió.',
      'claim_closed'                       => 'Reclamo cerrado correctamente.',
      'claim_close_denied'                 => 'Solo el solicitante puede cerrar este reclamo.',
      'claim_not_closable'                 => 'Este reclamo ya no se puede cerrar porque su estado cambió.',
      'claim_too_many_images'              => 'Máximo 5 imágenes por reclamo.',
      'claim_invalid_image'                => 'Imagen inválida. Permitidos: JPG, JPEG o PNG hasta 5 MB.',
      'claim_invalid_attachment'           => 'Adjunto inválido. Permitidos: PDF, DOC, DOCX, XLS o XLSX hasta 5 MB.',
      'file_not_found'                     => 'Archivo no encontrado.',
      'provider_not_found'                 => 'Proveedor no encontrado.',
      // SPEC 89 — see the note next to the English pair.
      'not_found'                          => 'No encontrado.',
      'forbidden'                          => 'No tienes acceso a este recurso.',
      // SPEC 90.
      'service_request_created'            => 'Solicitud de servicio creada correctamente.',
      'service_request_too_many_images'    => 'Máximo 5 imágenes por solicitud.',
      'service_request_invalid_image'      => 'Imagen inválida. Permitidos: JPG, JPEG o PNG hasta 5 MB.',
      'service_request_invalid_attachment' => 'Adjunto inválido. Permitidos: PDF, DOC, DOCX, XLS o XLSX hasta 5 MB.',
      'service_request_too_many_attachments' => 'Solo se permite un adjunto por solicitud.',
      'provider_not_eligible'              => 'El proveedor seleccionado no puede recibir esta solicitud.',
      // SPEC 95.
      'service_request_not_found'          => 'Solicitud de servicio no encontrada.',
      'service_request_forbidden'          => 'No tienes permiso sobre esta solicitud.',
      'service_request_not_cancellable'    => 'Esta solicitud ya no se puede cancelar.',
      'service_request_cancelled'          => 'Solicitud cancelada correctamente.',
      // SPEC 96.
      'service_request_updated'            => 'Solicitud actualizada correctamente.',
      'service_request_not_editable'       => 'Esta solicitud ya no se puede editar.',
      // SPEC 97 — see the note next to the English key.
      'provider_role_required'             => 'Tu cuenta no tiene el rol de proveedor.',
      // SPEC 100 — see the note next to the English block.
      'service_offer_created'              => 'Oferta enviada correctamente.',
      'service_offer_provider_not_owned'   => 'El proveedor indicado no pertenece a su cuenta.',
      'service_offer_provider_not_active'  => 'Su proveedor no está activo. Revise la vigencia de la licencia.',
      'service_offer_own_request'          => 'No puede ofertar sobre su propia solicitud.',
      'service_request_not_offerable'      => 'Esta solicitud ya no admite ofertas.',
      'service_offer_category_mismatch'    => 'Su proveedor no atiende la categoría de esta solicitud.',
      'service_offer_already_sent'         => 'Ya tiene una oferta activa en esta solicitud.',
      'service_offer_amount_required'      => 'Indique el monto para este tipo de precio.',
      'service_offer_amount_not_allowed'   => 'Una oferta a presupuestar en sitio no lleva monto.',
      'service_offer_tax_without_amount'   => 'No puede indicar si el impuesto está incluido sin un monto.',
      'service_offer_duration_incomplete'  => 'Indique la duración y su unidad, o ninguna de las dos.',
      // SPEC 105 — see the note next to the English block.
      'service_offer_updated'              => 'Oferta actualizada correctamente.',
      'service_offer_withdrawn'            => 'Oferta retirada correctamente.',
      'service_offer_not_editable'         => 'Esta oferta ya no se puede modificar.',
      'service_offer_not_withdrawable'     => 'Esta oferta ya no se puede retirar.',
      // SPEC 106 — see the note next to the English block.
      'service_offer_accepted'             => 'Oferta adjudicada correctamente.',
      'service_offer_not_acceptable'       => 'Esta oferta ya no se puede aceptar.',
      'service_offer_expired'              => 'Esta oferta ha caducado.',
      'service_request_not_assignable'     => 'Esta solicitud ya no admite adjudicar una oferta.',
      // SPEC 108 — see the note next to the English block.
      'service_request_closed'             => 'Solicitud cerrada correctamente.',
      'service_request_not_closable'       => 'Esta solicitud ya no se puede cerrar.',
      'service_request_provider_missing'   => 'Esta solicitud no tiene proveedor asignado y no se puede calificar.',
      // SPEC 121 — see the note next to the English block.
      'service_request_rejected'           => 'Solicitud cancelada correctamente.',
      'service_request_not_rejectable'     => 'Esta solicitud ya no se puede cancelar.',
      // SPEC 115 — see the note next to the English block.
      'chat_not_configured'                => 'El chat no está disponible en este momento.',
      'chat_token_failed'                  => 'No se pudo iniciar el chat. Intentá de nuevo.',
      // SPEC 127 — ver la nota junto al bloque en inglés.
      'missing_phone'                      => 'El parámetro phone es obligatorio.',
      'invalid_phone'                      => 'El número de teléfono no es válido.',
      // SPEC 128 — ver la nota junto al bloque en inglés.
      'missing_condominium'                => 'El parámetro condominium es obligatorio.',
      'missing_unit'                       => 'El parámetro unit es obligatorio.',
      'invalid_condominium'                => 'El término de búsqueda de condominium es demasiado corto.',
      'invalid_unit'                       => 'El término de búsqueda de unit es demasiado corto.',
      // SPEC 130 — ver la nota junto al bloque en inglés.
      'invalid_payload'                    => 'El campo payload falta o no es un objeto JSON válido.',
      'missing_file'                       => 'El archivo del comprobante es obligatorio.',
      // SPEC 140 — ver la nota junto al bloque en inglés.
      'payment_receipt_push_title'           => 'Comprobante N.º @number generado',
      'payment_receipt_push_body'            => 'Tu comprobante de pago (Ref. @ref) ya está disponible. Código: @code.',
      'payment_receipt_mail_subject'         => 'Comprobante de pago N.º @number',
      'payment_receipt_mail_heading'         => 'Tu comprobante de pago',
      'payment_receipt_mail_intro'           => 'Hola @name, adjuntamos el comprobante de tu pago en @condominium.',
      'payment_receipt_mail_intro_anonymous' => 'Hola, adjuntamos el comprobante de tu pago en @condominium.',
      'payment_receipt_mail_footer'          => 'Conserve este documento como respaldo de su pago.',
      'payment_receipt_mail_label_reference' => 'Referencia',
      'payment_receipt_mail_label_amount'    => 'Valor',
      'payment_receipt_mail_label_date'      => 'Fecha de pago',
      'payment_receipt_mail_label_code'      => 'Código',
      // SPEC 154 — texts of the push and of the inbox row, written in both
      // languages by the server. <type>_push_title / <type>_push_body follow
      // payment_receipt_push_*; notification_label_* are the loose labels a
      // push line and a mail row share.
      'notification_label_reason'    => 'Motivo',
      'notification_label_reference' => 'Referencia',
      'payment_approved_push_title'  => 'Pago aprobado — Ref. @ref',
      'payment_approved_push_body'   => "Tu pago de @amount ha sido aprobado.\n@reference_label: @ref\nGracias.",
      'payment_cancelled_push_title' => 'Pago anulado — Ref. @ref',
      'payment_cancelled_push_body'  => 'Tu pago de @amount ha sido anulado.',
      'receipt_sent_push_title'      => 'Nueva alícuota generada',
      'receipt_sent_push_body'       => "Nueva alícuota registrada para @unit\nValor total: @amount",
      'extra_fee_sent_push_title'    => 'Nueva alícuota extra generada',
      'extra_fee_sent_push_body'     => "Nueva alícuota extra registrada para @unit\nValor total: @amount",
      'reservation_created_push_title'          => 'Reserva creada',
      'reservation_created_push_body'           => 'Tu reserva del área "@area" ha sido confirmada.',
      'reservation_created_push_body_no_area'   => 'Tu reserva ha sido confirmada.',
      'reservation_cancelled_push_title'        => 'Reserva cancelada',
      'reservation_cancelled_push_body'         => 'Tu reserva del área "@area" ha sido cancelada por un operador.',
      'reservation_cancelled_push_body_no_area' => 'Tu reserva ha sido cancelada por un operador.',
      'reservation_label_date'                  => 'Fecha',
      'reservation_label_schedule'              => 'Horario',
      'reservation_next_day_marker'             => '(+1 día)',
      'claim_noun_claim'                                      => 'reclamo',
      'claim_noun_requirement'                                => 'requerimiento',
      'claim_label_claim'                                     => 'Reclamo',
      'claim_label_requirement'                               => 'Requerimiento',
      'claim_status_received'                                 => 'Recibido',
      'claim_status_in_progress'                              => 'En proceso',
      'claim_status_resolved'                                 => 'Resuelto',
      'claim_status_closed'                                   => 'Cerrado',
      'claim_visibility_public'                               => 'Público',
      'claim_visibility_private'                              => 'Privado',
      'claim_attachment_one_image'                            => '1 imagen',
      'claim_attachment_images'                               => '@number imágenes',
      'claim_attachment_one_document'                         => '1 documento',
      'claim_created_push_title'                              => '@type recibido',
      'claim_created_push_body_received'                      => 'Recibido el @date',
      'claim_published_push_title'                            => 'Nuevo @noun en tu condominio',
      'claim_published_push_body_published'                   => 'Publicado el @date',
      'claim_transaction_created_push_title'                  => 'Tu @noun pasó a "@status"',
      'claim_transaction_created_push_title_reply'            => 'Nueva respuesta en tu @noun',
      'claim_transaction_created_push_title_update'           => 'Novedad en tu @noun',
      'claim_transaction_created_push_title_neighbour_reply'  => 'Nueva respuesta en un @noun de tu condominio',
      'claim_transaction_created_push_title_neighbour_update' => 'Novedad en un @noun de tu condominio',
      'claim_transaction_created_push_body_status'            => 'Estado: @status',
      'claim_transaction_created_push_body_status_date'       => 'Estado: @status · @date',
      'service_label_provider'                   => 'Proveedor',
      'service_label_category'                   => 'Categoría',
      'service_label_condominium'                => 'Condominio',
      'service_label_start'                      => 'Inicio',
      'service_label_amount'                     => 'Monto',
      'service_request_open_push_title'          => 'Nueva solicitud de servicio',
      'service_request_direct_push_title'        => 'Nueva solicitud directa para ti',
      'service_offer_received_push_title'        => 'Nueva oferta recibida',
      'service_offer_received_push_title_direct' => 'Tu proveedor tomó el trabajo',
      'service_offer_received_push_body_direct'  => 'El proveedor envió su presupuesto y tomó el trabajo.',
      'service_offer_withdrawn_push_title'       => 'Oferta retirada',
      'service_offer_accepted_push_title'        => '¡Fuiste seleccionado!',
      'service_offer_rejected_push_title'        => 'Ya se seleccionó un proveedor',
      'service_request_cancelled_push_title'     => 'Solicitud cancelada',
      'service_request_rated_push_title'         => '¡Te calificaron!',
      'service_request_rated_push_body_star'     => '@stars estrellas',
      'service_request_rated_push_body_stars'    => '@stars estrellas',
      'service_request_rejected_push_title'      => 'El proveedor canceló tu solicitud',
      'chat_message_push_title'        => 'Nuevo mensaje de @sender',
      'chat_message_push_body_request' => 'Solicitud: @title',
      // SPEC 154 — the fourteen emails addressed to a resident or a provider:
      // <mail key>_mail_subject / _intro / _heading / _footer, plus the labels
      // and the sentences several of them share (mail_*, service_mail_*).
      'mail_greeting'                                         => 'Hola',
      'mail_greeting_name'                                    => 'Hola @name',
      'mail_label_subject'                                    => 'Asunto',
      'mail_label_area'                                       => 'Área',
      'mail_label_unit'                                       => 'Vivienda',
      'mail_label_duration'                                   => 'Duración',
      'mail_label_type'                                       => 'Tipo',
      'mail_label_status'                                     => 'Estado',
      'mail_label_received_on'                                => 'Recibido el',
      'mail_label_description'                                => 'Descripción',
      'mail_label_comment'                                    => 'Comentario',
      'mail_label_start_date'                                 => 'Fecha de inicio',
      'mail_label_stars'                                      => 'Estrellas',
      'reservation_created_user_mail_subject'                 => 'Reserva confirmada — @area, @date',
      'reservation_created_user_mail_title'                   => 'Reserva confirmada',
      'reservation_created_user_mail_intro'                   => 'Tu reserva ha sido confirmada.',
      'reservation_cancelled_user_mail_subject'               => 'Reserva cancelada — @area, @date',
      'reservation_cancelled_user_mail_title'                 => 'Reserva cancelada',
      'reservation_cancelled_user_mail_intro'                 => 'Tu reserva ha sido cancelada por un operador.',
      'reservation_cancelled_user_mail_footer'                => 'Si crees que se trata de un error, comunícate con la administración de tu condominio.',
      'reservation_user_mail_footer'                          => 'Reserva #@nid',
      'claim_created_requester_mail_subject'                  => '@type recibido — @subject',
      'claim_created_requester_mail_intro'                    => 'Hemos recibido tu @noun. Será revisado por la administración y te notificaremos cualquier novedad.',
      'claim_published_neighbour_mail_subject'                => 'Nuevo @noun en tu condominio — @subject',
      'claim_published_neighbour_mail_intro'                  => 'Se publicó un nuevo @noun en tu condominio.',
      'claim_transaction_requester_mail_subject'              => 'Novedad en tu @noun — @subject',
      'claim_transaction_requester_mail_intro'                => 'Tu @noun tiene una novedad.',
      'claim_transaction_neighbour_mail_subject'              => 'Novedad en un @noun de tu condominio — @subject',
      'claim_transaction_neighbour_mail_intro'                => 'Un @noun de tu condominio tiene una novedad.',
      'service_mail_title'                                    => 'Solicitud #@nid',
      'service_mail_footer_review'                            => 'Revisa la solicitud en la app.',
      'service_mail_footer_button'                            => 'Puedes ver el detalle completo desde el botón de abajo.',
      'service_mail_button_view'                              => 'Ver solicitud',
      'service_request_provider_mail_heading'                 => 'Nueva solicitud de servicio',
      'service_request_provider_mail_heading_direct'          => 'Nueva solicitud directa',
      'service_request_provider_mail_intro'                   => 'Un residente creó una solicitud de servicio en una de tus categorías.',
      'service_request_provider_mail_intro_direct'            => 'Un residente creó una solicitud de servicio y te la asignó directamente.',
      'service_request_offer_resident_mail_subject'           => 'Nueva oferta recibida',
      'service_request_offer_resident_mail_subject_direct'    => 'Tu proveedor tomó el trabajo',
      'service_request_offer_resident_mail_intro'             => 'Recibiste una nueva oferta para tu solicitud de servicio.',
      'service_request_offer_resident_mail_intro_direct'      => 'El proveedor que elegiste envió su presupuesto y tomó el trabajo. Tu solicitud queda adjudicada.',
      'service_request_offer_withdrawn_resident_mail_subject' => 'Oferta retirada',
      'service_request_offer_withdrawn_resident_mail_intro'   => 'El proveedor retiró la oferta que había enviado para tu solicitud de servicio.',
      'service_request_offer_accepted_provider_mail_subject'  => 'Fuiste seleccionado',
      'service_request_offer_accepted_provider_mail_heading'  => '¡Fuiste seleccionado!',
      'service_request_offer_accepted_provider_mail_intro'    => 'Tu oferta fue elegida para esta solicitud de servicio.',
      'service_request_offer_rejected_provider_mail_subject'  => 'Solicitud adjudicada',
      'service_request_offer_rejected_provider_mail_heading'  => 'Ya se seleccionó un proveedor',
      'service_request_offer_rejected_provider_mail_intro'    => 'Se seleccionó a otro proveedor para esta solicitud de servicio.',
      'service_request_cancelled_provider_mail_subject'       => 'Solicitud cancelada',
      'service_request_cancelled_provider_mail_intro'         => 'El residente canceló esta solicitud de servicio.',
      'service_request_rated_provider_mail_subject'           => 'Te calificaron',
      'service_request_rated_provider_mail_intro'             => 'El residente calificó tu trabajo en esta solicitud de servicio.',
      'service_request_rejected_resident_mail_subject'        => 'El proveedor canceló tu solicitud',
      'service_request_rejected_resident_mail_intro'          => 'El proveedor que habías elegido no puede tomar el trabajo, así que tu solicitud quedó cancelada.',
      'service_request_rejected_resident_mail_footer'         => 'Puedes crear una nueva solicitud desde el botón de abajo.',
      // SPEC 147 — ver la nota junto al bloque en inglés.
      'receipt_verify_title'              => 'Verificación de comprobante',
      'receipt_verify_valid'              => 'Comprobante válido',
      'receipt_verify_voided'             => 'Comprobante anulado',
      'receipt_verify_superseded'         => 'Reemplazado por una versión más reciente',
      'receipt_verify_not_found'          => 'Comprobante no encontrado',
      'receipt_verify_too_many_attempts'  => 'Demasiados intentos. Inténtalo de nuevo más tarde.',
      'receipt_verify_label_number'       => 'Comprobante N.º',
      'receipt_verify_label_paid'         => 'Fecha de pago',
      'receipt_verify_label_version'      => 'Versión',
      'receipt_verify_label_issued'       => 'Fecha de emisión',
      'receipt_verify_label_amount'       => 'Importe',
      'receipt_verify_label_condominium'  => 'Condominio',
      'receipt_verify_form_label'         => 'Verificar otro comprobante',
      'receipt_verify_form_label_code'    => 'Código del comprobante',
      'receipt_verify_form_submit'        => 'Verificar',
    ],
  ];

  // Safe fallback: unknown language or key returns the key itself.
  if (!isset($catalogue[$lang][$key])) {
    return $key;
  }

  $message = $catalogue[$lang][$key];

  return empty($replacements) ? $message : strtr($message, $replacements);
}

/**
 * Translates a catalogue key into every supported language at once (SPEC 154).
 *
 * The shape is the one myapi_notification_create() takes as 'title_i18n' /
 * 'body_i18n' and myapi_onesignal_send() takes as a per-language text, so a
 * trigger writes its text once and hands the same map to the inbox and to the
 * push.
 *
 * A replacement is either a scalar, used as-is in both languages (a name, an
 * amount, a date), or a map ['es' => ..., 'en' => ...] for a fragment that is
 * translated too — typically the result of another call to this function:
 *
 *   myapi_t_all('some_push_body', [
 *     '@name'   => $name,
 *     '@status' => myapi_t_all('some_status_label'),
 *   ]);
 *
 * A map that lacks a language contributes an empty string for it.
 *
 * @param string $key           Stable catalogue key (English, snake_case).
 * @param array  $replacements  Placeholder map; each value a scalar or a
 *                              per-language map.
 *
 * @return array  ['es' => string, 'en' => string], always in that order.
 */
function myapi_t_all($key, $replacements = []) {
  $texts = [];

  foreach (['es', 'en'] as $lang) {
    $resolved = [];
    foreach ($replacements as $placeholder => $value) {
      if (is_array($value)) {
        $value = isset($value[$lang]) ? $value[$lang] : '';
      }
      $resolved[$placeholder] = $value;
    }
    $texts[$lang] = myapi_t($key, $resolved, $lang);
  }

  return $texts;
}

/**
 * Builds one text per supported language with a callback (SPEC 154).
 *
 * The companion of myapi_t_all() for a text that is not one catalogue key but
 * the result of a builder taking the language — a push body made of several
 * lines, some of them conditional:
 *
 *   myapi_t_each(fn($lang) => myapi_some_push_body($row, $lang));
 *
 * @param callable $build  Receives the language code, returns the text.
 *
 * @return array  ['es' => string, 'en' => string], always in that order.
 */
function myapi_t_each(callable $build) {
  return [
    'es' => (string) $build('es'),
    'en' => (string) $build('en'),
  ];
}

/**
 * Adds the recipient's language to the params of a mail (SPEC 154).
 *
 * The mail formatters of the keys addressed to an end user read
 * $params['lang'] and take their texts from the catalogue in that language.
 * The language is the recipient's users.language, read here, when the mail is
 * ENQUEUED: the rest of the params travel resolved at that moment too, and
 * the language is one more of them. An account without a supported language
 * gets 'es' (myapi_user_language()).
 *
 * @param array  $params   Params of the mail, already resolved and escaped.
 * @param object $account  Loaded account of the recipient.
 *
 * @return array  The same params with 'lang' set to 'es' or 'en'.
 */
function myapi_mail_params_for_account(array $params, $account) {
  module_load_include('inc', 'myapi', 'includes/myapi.user');

  $params['lang'] = myapi_user_language($account);

  return $params;
}
