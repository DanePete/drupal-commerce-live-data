<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data;

use Drupal\Component\Datetime\Time;

/**
 * A clock tests can move, for TTLs, cooldowns and retention.
 *
 * Only the current time is faked; the request time stays real, which is
 * what cache backends compare expiry against. The module checks expiry
 * against the current time itself, so moving this clock is enough.
 */
class TestTime extends Time {

  /**
   * The faked Unix time, or NULL for the real clock.
   */
  public static ?int $now = NULL;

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
