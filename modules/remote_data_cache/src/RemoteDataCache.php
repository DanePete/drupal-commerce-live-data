<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stores remote answers with a fresh window and optional stale windows.
 *
 * Each entry carries its own times, checked against the current time. Cache
 * backends judge expiry by the request start time, which in a long-running
 * process (a queue worker, a Drush command) would keep an entry alive far
 * past its TTL: exactly the stale answer this component exists to bound.
 */
final class RemoteDataCache {

  /**
   * Constructs a new RemoteDataCache.
   */
  public function __construct(
    #[Autowire(service: 'cache.remote_data_cache')]
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
  ) {}

  /**
   * Reads several entries that are still usable in some way.
   *
   * @param string[] $cids
   *   The cache IDs.
   *
   * @return array<string, \Drupal\remote_data_cache\CacheEntry>
   *   Entries that are fresh or within a stale window, keyed by cache ID.
   */
  public function getMultiple(array $cids): array {
    if ($cids === []) {
      return [];
    }
    $items = $this->cache->getMultiple($cids);
    $now = $this->time->getCurrentTime();
    $entries = [];
    foreach ($items as $cid => $item) {
      $data = $item->data;
      if (!is_array($data) || !array_key_exists('value', $data) || !isset($data['stored'], $data['fresh'])) {
        continue;
      }
      $entry = new CacheEntry(
        $data['value'],
        (int) $data['stored'],
        (int) $data['fresh'],
        (int) ($data['revalidate'] ?? $data['fresh']),
        (int) ($data['error'] ?? $data['fresh']),
      );
      if ($entry->isFresh($now) || $entry->canRevalidate($now) || $entry->canServeOnError($now)) {
        $entries[(string) $cid] = $entry;
      }
    }
    return $entries;
  }

  /**
   * Stores an answer.
   *
   * @return \Drupal\remote_data_cache\CacheEntry|null
   *   The stored entry, or NULL when the policy stores nothing.
   */
  public function set(string $cid, mixed $value, CachePolicy $policy): ?CacheEntry {
    return $this->setMultiple([$cid => [$value, $policy]])[$cid] ?? NULL;
  }

  /**
   * Stores several answers in one write.
   *
   * @param array<string, array{0: mixed, 1: \Drupal\remote_data_cache\CachePolicy}> $items
   *   Answers and their policies, keyed by cache ID.
   *
   * @return array<string, \Drupal\remote_data_cache\CacheEntry>
   *   The stored entries, keyed by cache ID; answers whose policy stores
   *   nothing are left out.
   */
  public function setMultiple(array $items): array {
    $now = $this->time->getCurrentTime();
    $entries = [];
    $writes = [];
    foreach ($items as $cid => [$value, $policy]) {
      if (!$policy->stores()) {
        continue;
      }
      $fresh = $now + max(0, $policy->ttl);
      $entry = new CacheEntry($value, $now, $fresh, $fresh + max(0, $policy->staleWhileRevalidate), $fresh + max(0, $policy->staleIfError));
      $entries[(string) $cid] = $entry;
      $writes[(string) $cid] = [
        'data' => [
          'value' => $value,
          'stored' => $now,
          'fresh' => $entry->freshUntil,
          'revalidate' => $entry->revalidateUntil,
          'error' => $entry->errorUntil,
        ],
        'expire' => max($entry->revalidateUntil, $entry->errorUntil),
        'tags' => array_values(array_unique($policy->tags)),
      ];
    }
    if ($writes !== []) {
      $this->cache->setMultiple($writes);
    }
    return $entries;
  }

  /**
   * Deletes everything in the remote data cache.
   */
  public function deleteAll(): void {
    $this->cache->deleteAll();
  }

}
