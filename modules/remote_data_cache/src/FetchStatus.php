<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * Where a fetched answer came from, or why there is none.
 */
enum FetchStatus: string {

  // The source answered during this fetch.
  case Fetched = 'fetched';

  // A fresh cached answer.
  case Cached = 'cached';

  // A stale cached answer, served while a refresh runs after the response.
  case Stale = 'stale';

  // A stale cached answer, served because the source failed.
  case StaleOnError = 'stale_on_error';

  // The source was called and failed.
  case Failed = 'failed';

  // The source was not called (open circuit, or it failed earlier in this
  // process).
  case Skipped = 'skipped';

  /**
   * Whether the result carries an answer.
   */
  public function hasValue(): bool {
    return $this !== self::Failed && $this !== self::Skipped;
  }

}
