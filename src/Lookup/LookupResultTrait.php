<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Lookup;

use Drupal\commerce_live_data\LookupStatus;

/**
 * Shared behavior for lookup results.
 *
 * @property-read \Drupal\commerce_live_data\LookupStatus $status
 * @property-read \Drupal\commerce_live_data\LookupSource $source
 * @property-read int|null $expiresAt
 */
trait LookupResultTrait {

  /**
   * Returns how long a render of this result may be cached, in seconds.
   *
   * Failures, skips and stale answers are never cached (0), so a fragment
   * rendered during an outage, or just before a refresh lands, recovers as
   * soon as fresh data exists. Results without a known
   * expiry (no live data involved) may be cached permanently; their cache
   * tags handle invalidation.
   *
   * @param int $now
   *   The current Unix timestamp.
   */
  public function maxAge(int $now): int {
    if ($this->status->isFailure() || $this->source->isStale()) {
      return 0;
    }
    if ($this->expiresAt === NULL) {
      return -1;
    }
    return max(0, $this->expiresAt - $now);
  }

  /**
   * Whether the provider was asked (now or earlier) and answered.
   */
  public function isAnswered(): bool {
    return $this->status === LookupStatus::Found || $this->status === LookupStatus::NotFound;
  }

}
