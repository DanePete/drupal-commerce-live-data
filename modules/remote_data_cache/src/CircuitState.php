<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The state of a remote source's circuit breaker.
 */
enum CircuitState: string {

  // Calls go through; consecutive failures are being counted.
  case Closed = 'closed';

  // Calls are skipped until the cooldown ends.
  case Open = 'open';

  // The cooldown ended; one probe call is allowed through to test recovery.
  case HalfOpen = 'half_open';

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Closed => new TranslatableMarkup('Closed (calls allowed)'),
      self::Open => new TranslatableMarkup('Open (calls skipped)'),
      self::HalfOpen => new TranslatableMarkup('Half-open (testing recovery)'),
    };
  }

}
