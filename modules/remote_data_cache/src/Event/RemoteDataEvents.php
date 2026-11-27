<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Event;

/**
 * Events dispatched by the remote data component.
 */
final class RemoteDataEvents {

  /**
   * Reports a remote source's circuit breaker changing state.
   *
   * @Event
   *
   * @see \Drupal\remote_data_cache\Event\CircuitStateEvent
   */
  public const string CIRCUIT_STATE = 'remote_data_cache.circuit_state';

}
