<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * How a fetch may use the cache.
 */
enum FetchMode {

  // Fresh cache first; stale while revalidating; stale when the source
  // fails; otherwise call the source. For displays.
  case CacheFirst;

  // Always call the source and store its answer; never read the cache. For
  // anything that commits money or stock.
  case NetworkOnly;

}
