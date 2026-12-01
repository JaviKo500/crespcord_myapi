<?php

/**
 * @file
 * OneSignal REST API integration for the myapi module.
 *
 * Isolated transport layer: it knows nothing about bulletins or the
 * myapi_notifications table. It receives a list of OneSignal External User IDs
 * plus a title/body/data payload and performs the HTTP call. Push is
 * best-effort: any failure is logged to watchdog and never throws, so a slow or
 * down OneSignal never breaks the caller (node save / cron).
 *
 * Credentials are read from Drupal variables, never hardcoded:
 *   - myapi_onesignal_app_id        App ID of the OneSignal project.
 *   - myapi_onesignal_rest_api_key  REST API Key (secret).
 * Set them in settings.php ($conf['myapi_onesignal_app_id'] = '...';) or with
 * `drush vset`.
 */

/**
 * OneSignal REST API endpoint for creating notifications.
 */
define('MYAPI_ONESIGNAL_ENDPOINT', 'https://onesignal.com/api/v1/notifications');

/**
 * Maximum number of external ids OneSignal accepts per request.
 */
define('MYAPI_ONESIGNAL_MAX_EXTERNAL_IDS', 2000);

/**
 * Maximum length (in characters) of the push body. A longer body is truncated
 * and an ellipsis is appended so the banner stays compact on the device; the
 * total, ellipsis included, never exceeds this limit. The inbox row keeps the
 * full text — only the push is shortened.
 */
define('MYAPI_ONESIGNAL_MAX_BODY_LENGTH', 200);

/**
 * Truncates a piece of push text to a length, appending "..." when it had to
 * cut. Multibyte-safe (drupal_strlen/drupal_substr), so an accented body is
 * never split mid-character. A trailing space before the cut is trimmed for
 * tidiness. The result, ellipsis included, never exceeds the limit.
 *
 * THE LENGTH IS A PARAMETER SINCE SPEC 116, and it defaults to the constant
 * this function has always used, so every existing caller is unchanged. The
 * chat preview needs THE SAME CUT WITH A DIFFERENT NUMBER (140 rather than
 * 200), and writing that a second time is the duplication Rule 3 of CLAUDE.md
 * exists to prevent: the multibyte handling, the ellipsis arithmetic and the
 * trailing-space trim are three chances to get it subtly different.
 *
 * @param string $body        Plain-text push text.
 * @param int    $max_length  Maximum length in characters, ellipsis included.
 *   Defaults to MYAPI_ONESIGNAL_MAX_BODY_LENGTH — today's value, so a caller
 *   that passes nothing cuts exactly where it always did.
 *
 * @return string  Text within the limit.
 */
function myapi_onesignal_truncate_body($body, $max_length = MYAPI_ONESIGNAL_MAX_BODY_LENGTH) {
  $body = (string) $body;
  $max_length = (int) $max_length;
  if (drupal_strlen($body) <= $max_length) {
    return $body;
  }
  $ellipsis = '...';
  $keep = $max_length - drupal_strlen($ellipsis);
  return rtrim(drupal_substr($body, 0, $keep)) . $ellipsis;
}

/**
 * Expands a push text into the per-language map OneSignal expects (SPEC 140).
 *
 * A string is the text every caller before SPEC 140 passes: the same words in
 * 'en' and 'es', exactly as the payload always carried them. An array is
 * ['es' => ..., 'en' => ...]; a missing language falls back to the other one,
 * so OneSignal never receives a blank heading for a user's language.
 *
 * The order is always 'en' then 'es', the order the payload has always had.
 *
 * @param string|array $text  The text, or one text per language.
 *
 * @return array  ['en' => string, 'es' => string].
 */
function myapi_onesignal_localize($text) {
  if (!is_array($text)) {
    $text = (string) $text;
    return ['en' => $text, 'es' => $text];
  }

  $es = isset($text['es']) ? (string) $text['es'] : '';
  $en = isset($text['en']) ? (string) $text['en'] : '';

  return [
    'en' => $en !== '' ? $en : $es,
    'es' => $es !== '' ? $es : $en,
  ];
}

/**
 * Whether both OneSignal credentials (app id + REST API key) are configured.
 *
 * @return bool
 */
function myapi_onesignal_is_configured() {
  return variable_get('myapi_onesignal_app_id', '') !== ''
    && variable_get('myapi_onesignal_rest_api_key', '') !== '';
}

/**
 * Sends a push notification through OneSignal, targeting users by their
 * External User ID (the app calls OneSignal.login(<uid>), so the external id is
 * the Drupal uid as a string).
 *
 * Best-effort: returns FALSE and logs a watchdog message on any problem
 * (missing config, HTTP error) but never throws.
 *
 * @param array  $external_ids  Drupal uids (int or string) to target.
 * @param string|array $title    Notification heading. A string goes out in
 *                               'en' and 'es' alike; since SPEC 140 it may also
 *                               be ['es' => ..., 'en' => ...], one per language
 *                               (see myapi_onesignal_localize()).
 * @param string|array $body     Notification content, same two shapes. Each
 *                               language is truncated on its own.
 * @param array  $data           Deep-link payload forwarded verbatim to the app
 *                               (e.g. ['target' => 'bulletin', 'id' => 812,
 *                               'notification_type' => 'bulletin']).
 * @param array  $options        Optional delivery options (SPEC 116). FIVE KEYS
 *   AND NOTHING ELSE; anything else in the array is ignored rather than passed
 *   through, so a typo cannot reach OneSignal as an unknown field:
 *     - 'collapse_id'    string. One notification that REPLACES the previous one
 *                        with the same id instead of stacking under it. What
 *                        turns twenty chat messages into one banner.
 *     - 'thread_id'      string. Native grouping on iOS.
 *     - 'android_group'  string. The same on Android.
 *     - 'ttl'            int, seconds. How long the platform keeps trying. A
 *                        push with no ttl is delivered whenever the device comes
 *                        back, however late that is.
 *     - 'timeout'        int, seconds, DEFAULT 30 — today's value, so a caller
 *                        that passes nothing waits exactly as long as it always
 *                        did. SPEC 116 lowers it to 5 for the one call that is
 *                        made SYNCHRONOUSLY inside a request: what is being
 *                        protected there is the PHP-FPM process, not a user,
 *                        because nobody is waiting for that response.
 *
 *   WITHOUT $options THE REQUEST IS BYTE FOR BYTE THE ONE OF BEFORE: every key
 *   is added only when given, and appended after 'data', so the payload of a
 *   bulletin and of a service notification does not change shape. That is a
 *   non-regression criterion of SPEC 116 and it is asserted, not assumed.
 *
 * @return bool  TRUE if every chunk was accepted (2xx), FALSE otherwise.
 */
function myapi_onesignal_send(array $external_ids, $title, $body, array $data, array $options = []) {
  $app_id = variable_get('myapi_onesignal_app_id', '');
  $rest_api_key = variable_get('myapi_onesignal_rest_api_key', '');

  if ($app_id === '' || $rest_api_key === '') {
    watchdog('myapi', 'OneSignal push skipped: myapi_onesignal_app_id and/or myapi_onesignal_rest_api_key are not set.', [], WATCHDOG_WARNING);
    return FALSE;
  }

  $external_ids = array_values(array_filter($external_ids, 'strlen'));
  if (empty($external_ids)) {
    return FALSE;
  }

  // One text per language (SPEC 140). Keep the push banner compact; the inbox
  // already stored the full text.
  $headings = myapi_onesignal_localize($title);
  $contents = array_map('myapi_onesignal_truncate_body', myapi_onesignal_localize($body));

  // The three string options and the numeric one, resolved ONCE: they are
  // properties of the notification, not of the chunk. An empty string or a
  // non-positive ttl counts as "not given" — passing OneSignal a blank
  // collapse_id would group every notification of the site into one.
  $extra = [];
  foreach (['collapse_id', 'thread_id', 'android_group'] as $key) {
    if (isset($options[$key]) && (string) $options[$key] !== '') {
      $extra[$key] = (string) $options[$key];
    }
  }
  if (isset($options['ttl']) && (int) $options['ttl'] > 0) {
    $extra['ttl'] = (int) $options['ttl'];
  }

  // 30 is what every caller before SPEC 116 waited, so an absent 'timeout' must
  // keep waiting it.
  $timeout = (isset($options['timeout']) && (int) $options['timeout'] > 0) ? (int) $options['timeout'] : 30;

  $ok = TRUE;

  // Chunk to OneSignal's per-request cap.
  foreach (array_chunk($external_ids, MYAPI_ONESIGNAL_MAX_EXTERNAL_IDS) as $chunk) {
    $payload = [
      'app_id'                    => $app_id,
      'include_external_user_ids' => array_map('strval', $chunk),
      'headings'                  => $headings,
      'contents'                  => $contents,
      'data'                      => $data,
    ];

    // Appended, never interleaved: with no options this is a no-op and the five
    // keys above are the whole request, exactly as before.
    $payload += $extra;

    $response = drupal_http_request(MYAPI_ONESIGNAL_ENDPOINT, [
      'method'  => 'POST',
      'headers' => [
        'Content-Type'  => 'application/json; charset=utf-8',
        'Authorization' => 'Basic ' . $rest_api_key,
      ],
      'data'    => drupal_json_encode($payload),
      'timeout' => $timeout,
    ]);

    $code = isset($response->code) ? (int) $response->code : 0;
    if ($code < 200 || $code >= 300) {
      $ok = FALSE;
      watchdog('myapi', 'OneSignal push failed: HTTP @code @error', [
        '@code'  => $code ?: 'none',
        '@error' => isset($response->error) ? $response->error : (isset($response->data) ? $response->data : ''),
      ], WATCHDOG_ERROR);
    }
  }

  return $ok;
}

/**
 * Queue worker for the OneSignal push queue (MYAPI_ONESIGNAL_QUEUE).
 *
 * Registered in myapi.module via hook_cron_queue_info(). Each queue item is one
 * batch of external ids plus the notification payload.
 *
 * Retry policy: if credentials are missing there is nothing to retry, so the
 * item is dropped with a warning. On a genuine transport failure the worker
 * throws, so the Queue API leaves the item claimed and retries it on the next
 * cron (accepted trade-off: a push may be delivered twice, the inbox never is).
 *
 * @param array $item  Queue payload: 'external_ids', 'title', 'body', 'data'.
 *   'title' and 'body' are a string (every item queued before SPEC 140) or
 *   ['es' => ..., 'en' => ...]; both are passed through as they come.
 *
 * @throws Exception  On a transport failure, to trigger a Queue API retry.
 */
function myapi_onesignal_queue_worker($item) {
  if (empty($item['external_ids'])) {
    return;
  }

  if (!myapi_onesignal_is_configured()) {
    watchdog('myapi', 'OneSignal push item dropped: credentials not configured.', [], WATCHDOG_WARNING);
    return;
  }

  $ok = myapi_onesignal_send(
    $item['external_ids'],
    isset($item['title']) ? $item['title'] : '',
    isset($item['body']) ? $item['body'] : '',
    isset($item['data']) && is_array($item['data']) ? $item['data'] : []
  );

  if (!$ok) {
    throw new Exception('OneSignal push failed; the Queue API will retry on the next cron.');
  }
}
