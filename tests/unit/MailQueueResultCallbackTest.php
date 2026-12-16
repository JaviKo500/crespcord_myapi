<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.mail_queue.inc';

/**
 * Records every call, so a test reads what the worker reported.
 */
function myapi_test_mail_result_recorder(array $item, $result) {
  $GLOBALS['myapi_test_mail_results'][] = ['item' => $item, 'result' => $result];
}

/**
 * A result callback that breaks, with an exception.
 */
function myapi_test_mail_result_thrower(array $item, $result) {
  $GLOBALS['myapi_test_mail_results'][] = ['item' => $item, 'result' => $result];
  throw new RuntimeException('The row is gone.');
}

/**
 * A result callback that breaks with an Error, which is not an Exception.
 */
function myapi_test_mail_result_type_error(array $item, $result) {
  throw new TypeError('Not an exception.');
}

/**
 * A real function WITHOUT the module prefix: the worker must never call it.
 */
function unprefixed_mail_result_recorder(array $item, $result) {
  $GLOBALS['myapi_test_mail_results'][] = ['item' => $item, 'result' => $result];
}

/**
 * Unit tests for the result callback of the mail queue (SPEC 150).
 *
 * The queue is generic transport. What it gained is a way to tell whoever
 * enqueued a mail how the send ENDED, without learning what a receipt is. The
 * tests pin the three things that make that safe:
 *
 *  - ONLY FINAL OUTCOMES ARE REPORTED. A failed attempt that will be retried
 *    is not an outcome yet.
 *  - THE NAME IS NOT TRUSTED. It comes out of a serialized queue row, so only
 *    an existing function with the module's prefix is ever called. A name with
 *    the prefix that does not exist is the one case that is logged.
 *  - A BROKEN CALLBACK CHANGES NOTHING ABOUT THE MAIL. It neither loses a mail
 *    that was sent nor makes the queue send it again.
 */
class MailQueueResultCallbackTest extends TestCase {

  protected function setUp(): void {
    myapi_test_queue_reset();
    myapi_test_mail_reset();
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_mail_results'] = [];
  }

  protected function tearDown(): void {
    myapi_test_mail_reset();
  }

  /**
   * A queue item as the worker receives it.
   */
  private function item(array $overrides = []) {
    return $overrides + [
      'key'             => 'payment_receipt',
      'to'              => 'p@example.com',
      'params'          => ['receipt_id' => 7],
      'attempts'        => 0,
      'result_callback' => 'myapi_test_mail_result_recorder',
    ];
  }

  public function testEnqueueStoresTheCallbackInTheItem() {
    $this->assertTrue(myapi_mail_queue_enqueue('payment_receipt', 'p@example.com', ['receipt_id' => 7], 'myapi_test_mail_result_recorder'));

    $items = myapi_test_queue_items(MYAPI_MAIL_QUEUE);
    $this->assertCount(1, $items);
    $this->assertSame('myapi_test_mail_result_recorder', $items[0]['data']['result_callback']);
    $this->assertSame(['receipt_id' => 7], $items[0]['data']['params']);
    $this->assertSame(0, $items[0]['data']['attempts']);
  }

  /**
   * Every other mail of the module: its item keeps the shape it always had.
   */
  public function testEnqueueWithoutACallbackAddsNoKey() {
    myapi_mail_queue_enqueue('reservation_created_user', 'p@example.com', []);

    $items = myapi_test_queue_items(MYAPI_MAIL_QUEUE);
    $this->assertSame(['key', 'to', 'params', 'attempts'], array_keys($items[0]['data']));
  }

  public function testAnInvalidRecipientEnqueuesNothingEvenWithACallback() {
    $this->assertFalse(myapi_mail_queue_enqueue('payment_receipt', 'roto', [], 'myapi_test_mail_result_recorder'));

    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
  }

  public function testASentMailReportsSentWithTheItem() {
    $item = $this->item();

    myapi_mail_queue_worker($item);

    $this->assertCount(1, myapi_test_mails());
    $this->assertSame([['item' => $item, 'result' => 'sent']], $GLOBALS['myapi_test_mail_results']);
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * A FAILED ATTEMPT THAT IS REQUEUED REPORTS NOTHING, and the requeued item
   * still carries the callback for the attempt that does end it.
   */
  public function testAFailedAttemptThatWillBeRetriedReportsNothing() {
    myapi_test_mail_reset(FALSE);

    foreach ([0, MYAPI_MAIL_QUEUE_MAX_ATTEMPTS - 2] as $attempts) {
      myapi_test_queue_reset();
      myapi_mail_queue_worker($this->item(['attempts' => $attempts]));

      $requeued = myapi_test_queue_items(MYAPI_MAIL_QUEUE);
      $this->assertCount(1, $requeued, 'attempts = ' . $attempts);
      $this->assertSame($attempts + 1, $requeued[0]['data']['attempts']);
      $this->assertSame('myapi_test_mail_result_recorder', $requeued[0]['data']['result_callback']);
    }

    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
  }

  public function testTheLastFailedAttemptReportsFailedOnce() {
    myapi_test_mail_reset(FALSE);

    myapi_mail_queue_worker($this->item(['attempts' => MYAPI_MAIL_QUEUE_MAX_ATTEMPTS - 1]));

    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertCount(1, $GLOBALS['myapi_test_mail_results']);
    $this->assertSame('failed', $GLOBALS['myapi_test_mail_results'][0]['result']);
  }

  /**
   * The whole life of a mail that never leaves: three attempts, one report.
   */
  public function testThreeFailedAttemptsReportFailedOnlyAfterTheThird() {
    myapi_test_mail_reset(FALSE);
    $item = $this->item();

    for ($run = 1; $run <= MYAPI_MAIL_QUEUE_MAX_ATTEMPTS; $run++) {
      myapi_test_queue_reset();
      myapi_mail_queue_worker($item);
      $requeued = myapi_test_queue_items(MYAPI_MAIL_QUEUE);

      if ($run < MYAPI_MAIL_QUEUE_MAX_ATTEMPTS) {
        $this->assertSame([], $GLOBALS['myapi_test_mail_results'], 'run ' . $run);
        $item = $requeued[0]['data'];
      }
    }

    $this->assertSame([], $requeued);
    $this->assertSame(['failed'], array_column($GLOBALS['myapi_test_mail_results'], 'result'));
  }

  public function testAMailCancelledOnPurposeReportsCancelled() {
    myapi_test_mail_reset(FALSE);
    $GLOBALS['myapi_test_mail_message'] = ['send' => FALSE, 'myapi_cancelled' => TRUE];

    myapi_mail_queue_worker($this->item());

    $this->assertSame(['cancelled'], array_column($GLOBALS['myapi_test_mail_results'], 'result'));
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * 'send' = FALSE without the cancel flag is a failed attempt like any other.
   */
  public function testAMailNotSentWithoutTheCancelFlagReportsNothingYet() {
    myapi_test_mail_reset(FALSE);
    $GLOBALS['myapi_test_mail_message'] = ['send' => FALSE];

    myapi_mail_queue_worker($this->item());

    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE));
  }

  /**
   * Items enqueued before SPEC 150 was deployed have no such key.
   */
  public function testAnItemWithoutACallbackIsProcessedAsBefore() {
    $item = $this->item();
    unset($item['result_callback']);

    myapi_mail_queue_worker($item);

    $this->assertCount(1, myapi_test_mails());
    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /**
   * @dataProvider uncallableCallbacks
   */
  public function testACallbackThatMustNotBeCalledIsIgnoredOnEveryOutcome($callback) {
    // Sent.
    myapi_mail_queue_worker($this->item(['result_callback' => $callback]));
    $this->assertCount(1, myapi_test_mails());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);

    // Dropped after the last attempt.
    myapi_test_mail_reset(FALSE);
    myapi_mail_queue_worker($this->item(['result_callback' => $callback, 'attempts' => MYAPI_MAIL_QUEUE_MAX_ATTEMPTS - 1]));

    // Cancelled.
    $GLOBALS['myapi_test_mail_message'] = ['send' => FALSE, 'myapi_cancelled' => TRUE];
    myapi_mail_queue_worker($this->item(['result_callback' => $callback]));

    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
  }

  public static function uncallableCallbacks() {
    return [
      'a real function without the prefix' => ['unprefixed_mail_result_recorder'],
      'a PHP built-in'                    => ['phpinfo'],
      'the prefix in the middle'          => ['x_myapi_test_mail_result_recorder'],
      'an empty string'                   => [''],
      'not a string: an array callable'   => [['MailQueueResultCallbackTest', 'uncallableCallbacks']],
      'not a string: a number'            => [7],
      'NULL'                              => [NULL],
    ];
  }

  /**
   * ONE OF THE MODULE'S OWN NAMES THAT DOES NOT EXIST IS NOT SILENT. It means
   * the cron request did not load the callback's file, or the function was
   * renamed: the mail is unaffected, but whoever enqueued it waits for an
   * outcome that never arrives. Nothing is called, nothing is requeued, and
   * each lost outcome leaves one warning that names it.
   */
  public function testAPrefixedCallbackThatDoesNotExistIsIgnoredWithAWarning() {
    $callback = 'myapi_test_mail_result_nobody_wrote';

    myapi_mail_queue_worker($this->item(['result_callback' => $callback]));

    $this->assertCount(1, myapi_test_mails(), 'the mail was sent');
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_mail_results']);
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_WARNING, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertSame(
      'Mail "payment_receipt": result callback myapi_test_mail_result_nobody_wrote does not exist; "sent" was not reported.',
      $GLOBALS['myapi_test_watchdog'][0]['text']
    );

    // The other two outcomes are lost the same way, and say so.
    $GLOBALS['myapi_test_watchdog'] = [];
    myapi_test_mail_reset(FALSE);
    $GLOBALS['myapi_test_mail_message'] = ['send' => FALSE, 'myapi_cancelled' => TRUE];
    myapi_mail_queue_worker($this->item(['result_callback' => $callback]));

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('"cancelled" was not reported', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * A requeued attempt has no outcome to lose yet: no warning for it.
   */
  public function testAMissingCallbackIsNotReportedOnAnAttemptThatWillBeRetried() {
    myapi_test_mail_reset(FALSE);

    myapi_mail_queue_worker($this->item(['result_callback' => 'myapi_test_mail_result_nobody_wrote']));

    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog'], 'only the retry warning');
    $this->assertStringContainsString('retry 1 queued', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /**
   * A BROKEN CALLBACK NEITHER LOSES NOR REPEATS A SENT MAIL: the worker does
   * not throw (cron would keep the item and send it again), nothing is
   * requeued, and the failure is logged.
   */
  public function testAnExceptionInTheCallbackDoesNotLoseOrRepeatTheMail() {
    myapi_mail_queue_worker($this->item(['result_callback' => 'myapi_test_mail_result_thrower']));

    $this->assertCount(1, myapi_test_mails(), 'the mail was sent once');
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'and not queued again');
    $this->assertCount(1, $GLOBALS['myapi_test_mail_results'], 'the callback ran once');
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('myapi_test_mail_result_thrower', $GLOBALS['myapi_test_watchdog'][0]['text']);
    $this->assertStringContainsString('The row is gone.', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAnErrorThatIsNotAnExceptionIsCaughtToo() {
    myapi_mail_queue_worker($this->item(['result_callback' => 'myapi_test_mail_result_type_error']));

    $this->assertCount(1, myapi_test_mails());
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
  }

  public function testAnExceptionInTheCallbackOnTheOtherOutcomesIsContainedToo() {
    myapi_test_mail_reset(FALSE);
    myapi_mail_queue_worker($this->item(['result_callback' => 'myapi_test_mail_result_thrower', 'attempts' => MYAPI_MAIL_QUEUE_MAX_ATTEMPTS - 1]));

    $GLOBALS['myapi_test_mail_message'] = ['send' => FALSE, 'myapi_cancelled' => TRUE];
    myapi_mail_queue_worker($this->item(['result_callback' => 'myapi_test_mail_result_thrower']));

    $this->assertSame(['failed', 'cancelled'], array_column($GLOBALS['myapi_test_mail_results'], 'result'));
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE));
  }

}
