<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

/**
 * How long one remote answer is kept, and how long it may be served stale.
 *
 * - ttl: how long the answer is fresh.
 * - staleWhileRevalidate: after it stops being fresh, how long it may still
 *   be served while a refresh runs after the response is sent.
 * - staleIfError: after it stops being fresh, how long it may still be
 *   served when the source fails.
 *
 * The windows are per answer so a consumer can keep a risky answer (an "in
 * stock") strictly fresh while letting harmless ones be served stale.
 */
final class CachePolicy {

  /**
   * Constructs a new CachePolicy.
   *
   * @param int $ttl
   *   Seconds the answer is fresh. 0 makes it stale at once: with a stale
   *   window it is still stored, so it can be served while revalidating or
   *   on error (HTTP's "max-age=0, stale-if-error=600").
   * @param int $staleWhileRevalidate
   *   Seconds past freshness it may be served while being refreshed.
   * @param int $staleIfError
   *   Seconds past freshness it may be served when the source fails.
   * @param string[] $tags
   *   Cache tags that invalidate the answer.
   */
  public function __construct(
    public readonly int $ttl,
    public readonly int $staleWhileRevalidate = 0,
    public readonly int $staleIfError = 0,
    public readonly array $tags = [],
  ) {}

  /**
   * Creates a policy that stores nothing, for answers that must not be kept.
   */
  public static function noStore(): self {
    return new self(0);
  }

  /**
   * Whether anything should be stored at all.
   */
  public function stores(): bool {
    return $this->ttl > 0 || $this->staleWhileRevalidate > 0 || $this->staleIfError > 0;
  }

}
