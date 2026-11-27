<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * A remote system the remote data component calls: an ERP, a CRM, an API.
 *
 * The module knows nothing about what it fetches. It needs only a stable
 * key and the breaker policy of each source; a consumer module implements
 * this interface, typically on a config entity.
 */
interface RemoteSourceInterface {

  /**
   * Returns the key that names this source in shared state.
   *
   * It keys the circuit breaker, the health record, the statistics and the
   * refresh locks. Keep it stable: changing it starts the source over.
   */
  public function getSourceKey(): string;

  /**
   * Returns a human-readable name, used in logs and the status page.
   */
  public function getSourceLabel(): string;

  /**
   * Returns the consecutive failures that open the circuit.
   */
  public function getCircuitThreshold(): int;

  /**
   * Returns how long an open circuit skips calls, in seconds.
   */
  public function getCircuitCooldown(): int;

  /**
   * Returns the call duration, in ms, past which a success counts as failure.
   *
   * A source answering just under its timeout holds workers as surely as one
   * timing out; counting such calls against the breaker lets it open. The
   * answer is still used. 0 turns this off.
   */
  public function getSlowCallThreshold(): int;

  /**
   * Returns the most time, in ms, one fetch may spend across its batches.
   *
   * Batches are called one after another; once this much time has gone,
   * the remaining batches are skipped (reason "budget") rather than making
   * the visitor wait for every one of them.
   */
  public function getRequestBudget(): int;

}
