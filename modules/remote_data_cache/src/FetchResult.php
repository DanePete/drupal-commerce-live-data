<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * The outcome of fetching one item.
 */
final class FetchResult {

  /**
   * Constructs a new FetchResult.
   *
   * @param \Drupal\remote_data_cache\FetchStatus $status
   *   The outcome.
   * @param mixed $value
   *   The answer, when the status has one.
   * @param \Drupal\remote_data_cache\FailureReason|null $reason
   *   Why the source produced no fresh answer (failures, skips, and stale
   *   answers served on error).
   * @param int|null $storedAt
   *   When the source produced the answer.
   * @param int|null $freshUntil
   *   Until when the answer is fresh; NULL when not stored.
   */
  public function __construct(
    public readonly FetchStatus $status,
    public readonly mixed $value = NULL,
    public readonly ?FailureReason $reason = NULL,
    public readonly ?int $storedAt = NULL,
    public readonly ?int $freshUntil = NULL,
  ) {}

}
