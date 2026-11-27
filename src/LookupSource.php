<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

/**
 * Where the data behind a lookup came from.
 */
enum LookupSource: string {

  // Fetched from the provider during this lookup.
  case Provider = 'provider';

  // Read fresh from the cache (display lookups only).
  case Cache = 'cache';

  // Read from the cache past its lifetime, while a refresh runs after the
  // response is sent (display lookups only).
  case Stale = 'stale';

  // Read from the cache past its lifetime because the provider failed
  // (display lookups only).
  case StaleOnError = 'stale_on_error';

  // Reused from a fetch made moments earlier in the same process.
  case Memo = 'memo';

  // The provider failed and the order item kept its last live price
  // (the "keep last" transaction policy).
  case Kept = 'kept';

  // The provider could not price the item in the cart's currency, and the
  // catalog price is in another one: the item keeps its current price.
  case Held = 'held';

  // No live data was used.
  case None = 'none';

  /**
   * Whether the data is past its lifetime.
   */
  public function isStale(): bool {
    return $this === self::Stale || $this === self::StaleOnError;
  }

}
