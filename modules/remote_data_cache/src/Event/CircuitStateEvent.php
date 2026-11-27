<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\RemoteSourceInterface;

/**
 * Reports a remote source's circuit breaker changing state.
 *
 * Dispatched when a circuit opens, re-opens after a failed probe, or closes.
 * Subscribers can page an on-call engineer or post to a chat channel.
 */
final class CircuitStateEvent extends Event {

  /**
   * Constructs a new CircuitStateEvent.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param \Drupal\remote_data_cache\CircuitState $previous
   *   The state before the change.
   * @param \Drupal\remote_data_cache\CircuitState $current
   *   The state after the change.
   * @param int $failures
   *   The consecutive failures counted.
   */
  public function __construct(
    public readonly RemoteSourceInterface $source,
    public readonly CircuitState $previous,
    public readonly CircuitState $current,
    public readonly int $failures,
  ) {}

}
