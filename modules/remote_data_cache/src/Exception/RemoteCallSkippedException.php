<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Exception;

use Drupal\remote_data_cache\FailureReason;

/**
 * Thrown when a remote call is skipped without reaching the source.
 *
 * A skip is cheap by design: it is how an outage stays an outage of live data
 * rather than an outage of the storefront.
 */
final class RemoteCallSkippedException extends \RuntimeException {

  /**
   * Constructs a new RemoteCallSkippedException.
   *
   * @param \Drupal\remote_data_cache\FailureReason $reason
   *   Either CircuitOpen or ShortCircuit.
   */
  public function __construct(
    public readonly FailureReason $reason,
  ) {
    parent::__construct(sprintf('Remote call skipped: %s.', $reason->value));
  }

}
