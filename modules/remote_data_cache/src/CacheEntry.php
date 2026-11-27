<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * One stored remote answer and the times it stays usable.
 */
final class CacheEntry {

  /**
   * Constructs a new CacheEntry.
   *
   * @param mixed $value
   *   The answer.
   * @param int $storedAt
   *   When it was stored (the source answered).
   * @param int $freshUntil
   *   Until when it is fresh.
   * @param int $revalidateUntil
   *   Until when it may be served stale while being refreshed.
   * @param int $errorUntil
   *   Until when it may be served stale when the source fails.
   */
  public function __construct(
    public readonly mixed $value,
    public readonly int $storedAt,
    public readonly int $freshUntil,
    public readonly int $revalidateUntil,
    public readonly int $errorUntil,
  ) {}

  /**
   * Whether the answer is fresh at a time.
   */
  public function isFresh(int $now): bool {
    return $now < $this->freshUntil;
  }

  /**
   * Whether it may be served stale while a refresh runs.
   */
  public function canRevalidate(int $now): bool {
    return $now < $this->revalidateUntil;
  }

  /**
   * Whether it may be served stale because the source failed.
   */
  public function canServeOnError(int $now): bool {
    return $now < $this->errorUntil;
  }

}
