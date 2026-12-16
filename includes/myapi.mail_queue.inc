<?php

/**
 * @file
 * Generic deferred mail queue for the myapi module.
 *
 * Isolated transport layer, reusable by any resource: it knows nothing about
 * reservations, payments or bulletins. A caller enqueues a drupal_mail() key, a
 * recipient and the already-resolved params; the worker performs the actual
 * send on the next cron run.
 *
 * Why a queue and not a synchronous drupal_mail(): N recipients are N SMTP
 * round trips. Sent inside the request, each one would add latency to the API
 * response and a stalled SMTP could hang the endpoint entirely. The accepted
 * trade-off is that the mail leaves on the next cron run.
 *
 * The params travel already resolved and escaped (strings, not nids), so the
 * message describes what was true at trigger time: a node deleted or renamed
 * between the trigger and the cron run neither breaks nor alters the send.
 */

/**
 * Queue name for deferred mail sending.
 *
 * The constant itself is defined in myapi.module (always loaded) because
 * hook_cron_queue_info() references it to register the worker; this file only
 * consumes it. The guard keeps a direct include of this file self-sufficient.
 */
if (!defined('MYAPI_MAIL_QUEUE')) {
  define('MYAPI_MAIL_QUEUE', 'myapi_mail_send');
}

/**
 * Maximum number of send attempts per mail item.
 *
 * A permanent SMTP rejection retried forever would repeat the same failing send
 * on every cron run; dropping on the first failure would lose legitimate mail to
 * a transient outage. A bounded counter covers both cases.
 */
define('MYAPI_MAIL_QUEUE_MAX_ATTEMPTS', 3);

/**
 * Final outcomes the worker reports to an item's result callback (SPEC 150).
 *
 * 'sent': the mail system accepted the message. 'failed': the last allowed
 * attempt failed and the item was dropped. 'cancelled': the formatter called
 * the mail off on purpose (SPEC 145).
 */
define('MYAPI_MAIL_RESULT_SENT', 'sent');
define('MYAPI_MAIL_RESULT_FAILED', 'failed');
define('MYAPI_MAIL_RESULT_CANCELLED', 'cancelled');

/**
 * Enqueues one mail for deferred delivery.
 *
 * One item per recipient, so an invalid address never drags the rest of the
 * batch down. Best-effort: an invalid or empty recipient is logged and skipped,
 * never thrown.
 *
 * @param string      $key              drupal_mail() key; must be handled by myapi_mail().
 * @param string      $to               Recipient email address.
 * @param array       $params           Params for the formatter, already resolved and escaped.
 * @param string|null $result_callback  Optional (SPEC 150). Name of a function
 *   the worker calls once with the item and the final outcome of the send; see
 *   myapi_mail_queue_report_result(). It travels in the item as a plain name,
 *   so it must be a function the cron request has loaded.
 *
 * @return bool  TRUE if the item was enqueued, FALSE if the recipient was invalid.
 */
function myapi_mail_queue_enqueue($key, $to, array $params, $result_callback = NULL) {
  if (!valid_email_address($to)) {
    watchdog('myapi', 'Mail "@key" skipped: invalid or empty recipient.', [
      '@key' => $key,
    ], WATCHDOG_WARNING);
    return FALSE;
  }

  $item = [
    'key'      => $key,
    'to'       => $to,
    'params'   => $params,
    'attempts' => 0,
  ];

  // Only present when asked for, so the items of every other mail keep the
  // exact shape they had before SPEC 150.
  if ($result_callback !== NULL) {
    $item['result_callback'] = $result_callback;
  }

  DrupalQueue::get(MYAPI_MAIL_QUEUE)->createItem($item);

  return TRUE;
}

/**
 * Queue worker: sends one mail item.
 *
 * Registered in myapi.module via hook_cron_queue_info().
 *
 * Retry policy: unlike the OneSignal worker, this one does not throw. A failed
 * send is re-enqueued with an incremented attempt counter up to
 * MYAPI_MAIL_QUEUE_MAX_ATTEMPTS, and dropped with an error afterwards, so a
 * permanently rejected address can never block the queue.
 *
 * A mail its formatter cancelled ON PURPOSE is not a failed send: a formatter
 * that decides the mail must not go out any more sets, besides
 * $message['send'] = FALSE, $message['myapi_cancelled'] = TRUE. Such an item
 * is dropped at once, with no retry and no entry here; the formatter logs its
 * own reason. A formatter that sets only 'send' = FALSE (something it needs
 * is missing right now) is still retried.
 *
 * SPEC 150: once the send has a FINAL outcome (sent, dropped after the last
 * attempt, or cancelled) the item's result callback, if it names one, is told.
 * A failed attempt that is requeued is not final and reports nothing.
 *
 * @param array $item  Queue payload: 'key', 'to', 'params', 'attempts' and,
 *   optionally, 'result_callback'.
 */
function myapi_mail_queue_worker($item) {
  if (empty($item['key']) || empty($item['to'])) {
    return;
  }

  $params = isset($item['params']) && is_array($item['params']) ? $item['params'] : [];
  $message = drupal_mail('myapi', $item['key'], $item['to'], language_default(), $params);

  if (empty($message['result']) && !empty($message['myapi_cancelled'])) {
    myapi_mail_queue_report_result($item, MYAPI_MAIL_RESULT_CANCELLED);
    return;
  }

  if (empty($message['result'])) {
    $attempts = isset($item['attempts']) ? (int) $item['attempts'] + 1 : 1;

    if ($attempts < MYAPI_MAIL_QUEUE_MAX_ATTEMPTS) {
      $item['attempts'] = $attempts;
      DrupalQueue::get(MYAPI_MAIL_QUEUE)->createItem($item);
      watchdog('myapi', 'Mail "@key" to @to failed; retry @n queued.', [
        '@key' => $item['key'],
        '@to'  => $item['to'],
        '@n'   => $attempts,
      ], WATCHDOG_WARNING);
    }
    else {
      watchdog('myapi', 'Mail "@key" to @to dropped after @n attempts.', [
        '@key' => $item['key'],
        '@to'  => $item['to'],
        '@n'   => $attempts,
      ], WATCHDOG_ERROR);
      myapi_mail_queue_report_result($item, MYAPI_MAIL_RESULT_FAILED);
    }

    return;
  }

  myapi_mail_queue_report_result($item, MYAPI_MAIL_RESULT_SENT);
}

/**
 * Tells an item's result callback how its send ended (SPEC 150).
 *
 * The queue stays generic: it does not know what the callback does with the
 * outcome, only that the item asked to be told. The callback receives the item
 * as it was processed and one of the MYAPI_MAIL_RESULT_* values.
 *
 * The name comes out of a serialized queue row, so it is not trusted: it is
 * called only when it is a string, starts with 'myapi_' and is a function that
 * exists. A value that is not one of the module's names is ignored in silence,
 * which is also what happens to the items with no callback at all. A name with
 * the prefix that does not exist is ignored too, with a warning: the mail is
 * unaffected, but its outcome is lost.
 *
 * Never throws. By the time this runs the send is already decided; an
 * exception escaping from here would make cron keep the item and send the same
 * mail again. It is logged instead.
 *
 * @param array  $item    The queue payload the worker processed.
 * @param string $result  One of the MYAPI_MAIL_RESULT_* values.
 */
function myapi_mail_queue_report_result(array $item, $result) {
  if (!isset($item['result_callback']) || !is_string($item['result_callback'])) {
    return;
  }

  $callback = $item['result_callback'];
  if (strpos($callback, 'myapi_') !== 0) {
    return;
  }

  if (!function_exists($callback)) {
    // One of the module's own names that this request cannot call: its file
    // was not loaded (hook_cron_queue_info() must load it) or the function
    // was renamed. Whoever enqueued the mail is waiting for an outcome that
    // will never arrive, so this one is not silent.
    watchdog('myapi', 'Mail "@key": result callback @callback does not exist; "@result" was not reported.', [
      '@key'      => isset($item['key']) ? $item['key'] : '',
      '@callback' => $callback,
      '@result'   => $result,
    ], WATCHDOG_WARNING);
    return;
  }

  try {
    $callback($item, $result);
  }
  catch (\Throwable $e) {
    watchdog('myapi', 'Mail "@key": result callback @callback failed on "@result": @error', [
      '@key'      => isset($item['key']) ? $item['key'] : '',
      '@callback' => $callback,
      '@result'   => $result,
      '@error'    => $e->getMessage(),
    ], WATCHDOG_ERROR);
  }
}
