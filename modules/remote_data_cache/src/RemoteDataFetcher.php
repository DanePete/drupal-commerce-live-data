<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Exception\RemoteCallSkippedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Fetches remote answers through the cache, the breaker and the invoker.
 *
 * The one entry point consumers need. Give it items keyed by cache ID, a
 * callable that asks the source for a batch of them, and a callable that
 * says how long each answer may be kept; it returns one FetchResult per item:
 *
 * - CacheFirst: a fresh cached answer is returned as is; a stale answer within
 *   its stale-while-revalidate window is returned and refreshed after the
 *   response is sent (one worker per item, held by a lock); otherwise the
 *   source is called in batches, and if it fails, a stale answer within its
 *   stale-if-error window is returned instead of nothing.
 * - NetworkOnly: the source is always called, and its answers are stored.
 *
 * Every call goes through RemoteCallInvoker, so the circuit breaker, the
 * per-process skip, health and statistics apply without the consumer doing
 * anything. The fetcher keeps no memory of its own between calls: a consumer
 * that asks twice in one request should keep its own per-request memo.
 */
final class RemoteDataFetcher implements DestructableInterface {

  /**
   * How long a refresh may hold an item's refresh lock, in seconds.
   */
  protected const int REFRESH_LOCK_TIMEOUT = 30;

  /**
   * Refreshes to run once the response has been sent.
   *
   * @var list<array{source: \Drupal\remote_data_cache\RemoteSourceInterface, requests: array<string, mixed>, fetch: callable, policy: callable, batch: int}>
   */
  protected array $refreshes = [];

  /**
   * Constructs a new RemoteDataFetcher.
   */
  public function __construct(
    protected RemoteDataCache $cache,
    protected RemoteCallInvoker $invoker,
    protected Statistics $statistics,
    #[Autowire(service: 'lock')]
    protected LockBackendInterface $lock,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.remote_data_cache')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Fetches items from a source.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param array<string, mixed> $requests
   *   The items to fetch, keyed by cache ID. The values are whatever the
   *   fetch callable understands.
   * @param callable(array<string, mixed>): array<string, mixed> $fetch
   *   Asks the source for a batch: receives requests keyed by cache ID and
   *   returns answers keyed by the same IDs, one for each (an item missing
   *   from the answer counts as an invalid response). Throws
   *   RemoteCallException when the call fails.
   * @param callable(mixed, string): \Drupal\remote_data_cache\CachePolicy $policy
   *   Receives an answer and its cache ID, and says how long the answer may
   *   be kept and served stale.
   * @param \Drupal\remote_data_cache\FetchMode $mode
   *   CacheFirst for displays, NetworkOnly for transactions.
   * @param int $batch_size
   *   The most items per call.
   *
   * @return array<string, \Drupal\remote_data_cache\FetchResult>
   *   One result per request, in the order given.
   */
  public function fetch(RemoteSourceInterface $source, array $requests, callable $fetch, callable $policy, FetchMode $mode = FetchMode::CacheFirst, int $batch_size = 50): array {
    if ($requests === []) {
      return [];
    }
    $now = $this->time->getCurrentTime();
    $results = [];
    $misses = $requests;
    $stale_for_error = [];
    $revalidate = [];
    if ($mode === FetchMode::CacheFirst) {
      foreach ($this->cache->getMultiple(array_map('strval', array_keys($requests))) as $cid => $entry) {
        if (!array_key_exists($cid, $requests)) {
          continue;
        }
        if ($entry->isFresh($now)) {
          $results[$cid] = new FetchResult(FetchStatus::Cached, $entry->value, NULL, $entry->storedAt, $entry->freshUntil);
        }
        elseif ($entry->canRevalidate($now) && self::canRefreshAfterResponse()) {
          $results[$cid] = new FetchResult(FetchStatus::Stale, $entry->value, NULL, $entry->storedAt, $entry->freshUntil);
          $revalidate[$cid] = $requests[$cid];
          $this->statistics->increment($source, 'stale');
        }
        else {
          // Only usable if the source fails. On a server that cannot refresh
          // after the response, an entry within its revalidation window
          // lands here too.
          $stale_for_error[$cid] = $entry;
          continue;
        }
        $this->statistics->increment($source, 'lookups');
        $this->statistics->increment($source, 'cache_hits');
        unset($misses[$cid]);
      }
    }

    if ($misses !== []) {
      $this->statistics->increment($source, 'lookups', count($misses));
      foreach ($this->call($source, $misses, $fetch, $policy, $batch_size) as $cid => $result) {
        $entry = $stale_for_error[$cid] ?? NULL;
        if (!$result->status->hasValue() && $entry !== NULL && ($entry->canServeOnError($now) || $entry->canRevalidate($now))) {
          $this->statistics->increment($source, 'stale');
          $result = new FetchResult(FetchStatus::StaleOnError, $entry->value, $result->reason, $entry->storedAt, $entry->freshUntil);
        }
        $results[$cid] = $result;
      }
    }

    if ($revalidate !== []) {
      $this->refreshes[] = [
        'source' => $source,
        'requests' => $revalidate,
        'fetch' => $fetch,
        'policy' => $policy,
        'batch' => $batch_size,
      ];
    }

    $ordered = [];
    foreach (array_keys($requests) as $cid) {
      $ordered[(string) $cid] = $results[$cid] ?? new FetchResult(FetchStatus::Failed, NULL, FailureReason::InvalidResponse);
    }
    return $ordered;
  }

  /**
   * {@inheritdoc}
   *
   * Runs the pending refreshes. Drupal calls this at kernel termination,
   * after the response was sent to the browser (FastCGI), so a refresh never
   * delays the page that triggered it.
   */
  public function destruct(): void {
    $this->runRefreshes();
  }

  /**
   * Runs the pending stale-while-revalidate refreshes now.
   *
   * @return int
   *   The number of items refreshed.
   */
  public function runRefreshes(): int {
    $refreshes = $this->refreshes;
    $this->refreshes = [];
    $count = 0;
    foreach ($refreshes as $refresh) {
      $locks = [];
      foreach (array_keys($refresh['requests']) as $cid) {
        // One worker refreshes an item; the others keep serving it stale.
        $name = self::refreshLockName($refresh['source']->getSourceKey(), (string) $cid);
        if ($this->lock->acquire($name, self::REFRESH_LOCK_TIMEOUT)) {
          $locks[$cid] = $name;
        }
      }
      if ($locks === []) {
        continue;
      }
      try {
        $this->call($refresh['source'], array_intersect_key($refresh['requests'], $locks), $refresh['fetch'], $refresh['policy'], $refresh['batch']);
        $count += count($locks);
      }
      catch (\Throwable $e) {
        // Background work must never surface; the invoker already recorded
        // any call failure.
        $this->logger->error('A background refresh of %source failed: @type.', [
          '%source' => $refresh['source']->getSourceLabel(),
          '@type' => get_class($e),
        ]);
      }
      finally {
        foreach ($locks as $name) {
          $this->lock->release($name);
        }
      }
    }
    if ($refreshes !== []) {
      // Statistics may already have been flushed for this request.
      $this->statistics->flush();
    }
    return $count;
  }

  /**
   * Whether a refresh queued now runs after the visitor has the response.
   *
   * PHP-FPM and LiteSpeed end the response before kernel termination; the
   * command line has no visitor. Elsewhere (Apache's mod_php, say) the
   * response only completes when the script does, so a refresh would sit on
   * the visitor's clock: there a stale answer is treated as a miss, and is
   * still served if the source fails (stale-if-error).
   *
   * $settings['remote_data_cache_refresh_after_response'] (TRUE or FALSE)
   * overrides the detection, for a server that has the function but cannot
   * use it (a proxy buffering the whole response), or the other way round.
   */
  public static function canRefreshAfterResponse(): bool {
    $setting = Settings::get('remote_data_cache_refresh_after_response');
    if (is_bool($setting)) {
      return $setting;
    }
    return PHP_SAPI === 'cli' || function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
  }

  /**
   * Returns the name of the lock held while one item is refreshed.
   */
  public static function refreshLockName(string $source_key, string $cid): string {
    return 'remote_data_cache_refresh:' . hash('sha256', $source_key . ':' . $cid);
  }

  /**
   * Returns how many refreshes are waiting for the end of the request.
   */
  public function pendingRefreshes(): int {
    return count($this->refreshes);
  }

  /**
   * Calls the source in batches and stores the answers.
   *
   * @param \Drupal\remote_data_cache\RemoteSourceInterface $source
   *   The source.
   * @param array<string, mixed> $requests
   *   The requests, keyed by cache ID.
   * @param callable(array<string, mixed>): array<string, mixed> $fetch
   *   The fetch callable.
   * @param callable(mixed, string): \Drupal\remote_data_cache\CachePolicy $policy
   *   The policy callable.
   * @param int $batch_size
   *   The most items per call.
   *
   * @return array<string, \Drupal\remote_data_cache\FetchResult>
   *   One result per request.
   */
  protected function call(RemoteSourceInterface $source, array $requests, callable $fetch, callable $policy, int $batch_size): array {
    $results = [];
    $started = hrtime(TRUE);
    $budget = $source->getRequestBudget();
    foreach (array_chunk($requests, max(1, $batch_size), TRUE) as $chunk) {
      if ($results !== [] && $budget > 0 && (hrtime(TRUE) - $started) / 1_000_000 >= $budget) {
        // The visitor has waited long enough; the rest are skipped, not
        // called one slow batch after another.
        foreach (array_keys($chunk) as $cid) {
          $results[(string) $cid] = new FetchResult(FetchStatus::Skipped, NULL, FailureReason::Budget);
        }
        $this->statistics->increment($source, 'skipped', count($chunk));
        continue;
      }
      try {
        $answers = $this->invoker->invoke($source, static fn (): mixed => $fetch($chunk));
      }
      catch (RemoteCallSkippedException $e) {
        foreach (array_keys($chunk) as $cid) {
          $results[(string) $cid] = new FetchResult(FetchStatus::Skipped, NULL, $e->reason);
        }
        continue;
      }
      catch (RemoteCallException $e) {
        foreach (array_keys($chunk) as $cid) {
          $results[(string) $cid] = new FetchResult(FetchStatus::Failed, NULL, $e->reason);
        }
        continue;
      }
      $answers = is_array($answers) ? $answers : [];
      $now = $this->time->getCurrentTime();
      $writes = [];
      foreach (array_keys($chunk) as $cid) {
        $cid = (string) $cid;
        if (array_key_exists($cid, $answers)) {
          $writes[$cid] = [$answers[$cid], $policy($answers[$cid], $cid)];
        }
      }
      // One write per batch, not one per item.
      $entries = $this->cache->setMultiple($writes);
      foreach (array_keys($chunk) as $cid) {
        $cid = (string) $cid;
        $results[$cid] = array_key_exists($cid, $writes)
          ? new FetchResult(FetchStatus::Fetched, $answers[$cid], NULL, $now, isset($entries[$cid]) ? $entries[$cid]->freshUntil : NULL)
          : new FetchResult(FetchStatus::Failed, NULL, FailureReason::InvalidResponse);
      }
    }
    return $results;
  }

}
