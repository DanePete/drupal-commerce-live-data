<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data;

use Drupal\Component\Datetime\Time;

/**
 * A clock tests can move, for TTLs, cooldowns and retention.
 *
 * The current time moves; the request time stays where the request
 * started, as in a long-running process. Cache backends compare expiry with
 * the request time, while the module checks expiry against the current time
 * itself, so moving the current time is enough.
 *
 * Both are fixed by a test, never left to the real clock: cache entries
 * expire from the faked current time, and a request time that stayed real
 * would drop them all as soon as the real date passed the test's clock.
 */
class TestTime extends Time {

  /**
   * The faked Unix time, or NULL for the real clock.
   */
  public static ?int $now = NULL;

  /**
   * The faked request start time, or NULL for the real one.
   */
  public static ?int $requestTime = NULL;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return self::$requestTime ?? parent::getRequestTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return self::$requestTime !== NULL ? (float) self::$requestTime : parent::getRequestMicroTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return self::$now ?? parent::getCurrentTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return self::$now !== NULL ? (float) self::$now : parent::getCurrentMicroTime();
  }

}
