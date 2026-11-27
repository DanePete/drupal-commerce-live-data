<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

/**
 * The outcome of a live data lookup.
 */
enum LookupStatus: string {

  // The provider returned data for the item.
  case Found = 'found';

  // The provider answered and said it has no data for the item. This is a
  // valid answer, cached with the negative TTL, and never trips the breaker.
  case NotFound = 'not_found';

  // The provider was called and failed (timeout, error, invalid response).
  case Failed = 'failed';

  // The provider was not called: its circuit is open, or it already failed
  // earlier in this request.
  case Skipped = 'skipped';

  // No provider applies, or the customer cannot be priced live (for example
  // an anonymous visitor when no anonymous customer key is configured).
  case NotApplicable = 'not_applicable';

  /**
   * Whether the lookup ended without usable live data because of an outage.
   */
  public function isFailure(): bool {
    return $this === self::Failed || $this === self::Skipped;
  }

}
