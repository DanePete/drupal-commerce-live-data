<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\remote_data_cache\CachePolicy;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\FetchMode;
use Drupal\remote_data_cache\FetchResult;
use Drupal\remote_data_cache\FetchStatus;
use Drupal\remote_data_cache\Hook\RemoteDataCacheRequirements;
use Drupal\remote_data_cache\RemoteDataCache;
use Drupal\remote_data_cache\RemoteDataFetcher;
use Drupal\Tests\commerce_live_data\TestSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests the remote data component on its own, with no Commerce source.
 *
 * Stale-while-revalidate, the background refresh and its lock, stale-if-
 * error, network-only fetches, batching and containment.
 */
#[CoversClass(RemoteDataFetcher::class)]
#[CoversClass(RemoteDataCache::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class RemoteDataFetcherTest extends LiveDataKernelTestBase {

  /**
   * The fetcher.
   */
  protected RemoteDataFetcher $fetcher;

  /**
   * The source.
   */
  protected TestSource $source;

  /**
   * The batches the source was asked for, as lists of item IDs.
   *
   * @var list<list<string>>
   */
  protected array $calls = [];

  /**
   * What the source currently answers, keyed by item ID.
   *
   * @var array<string, string>
   */
  protected array $values = [];

  /**
   * What the source throws, if anything.
   */
  protected ?\Throwable $failure = NULL;

  /**
   * How long the source takes to answer, in microseconds.
   */
  protected int $latency = 0;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // A real lock backend, so the refresh lock can be held by "another
    // worker" (another backend instance).
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->fetcher = $this->container->get('remote_data_cache.fetcher');
    $this->source = new TestSource(threshold: 1, cooldown: 60);
  }

  /**
   * Tests that fresh answers come from the cache without a call.
   */
  public function testCacheFirst(): void {
    $this->values = ['a' => 'one'];
    $first = $this->get(['a'], new CachePolicy(60))['test:a'];
    $this->assertSame(FetchStatus::Fetched, $first->status);
    $this->assertSame('one', $first->value);
    $this->assertSame(self::START + 60, $first->freshUntil);

    $this->newRequest();
    $second = $this->get(['a'], new CachePolicy(60))['test:a'];
    $this->assertSame(FetchStatus::Cached, $second->status);
    $this->assertSame('one', $second->value);
    $this->assertCount(1, $this->calls);
  }

  /**
   * Tests serving stale while a refresh runs after the response.
   */
  public function testStaleWhileRevalidate(): void {
    $policy = new CachePolicy(60, 30);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);
    $this->values = ['a' => 'two'];

    $this->advanceTime(61);
    $this->newRequest();
    $stale = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::Stale, $stale->status);
    $this->assertSame('one', $stale->value, 'The visitor gets the stale answer at once.');
    $this->assertCount(1, $this->calls, 'Nobody waited for the source.');
    $this->assertSame(1, $this->fetcher->pendingRefreshes());

    // The end of the request (kernel termination) runs the refresh.
    $this->assertSame(1, $this->fetcher->runRefreshes());
    $this->assertCount(2, $this->calls);
    $this->newRequest();
    $fresh = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::Cached, $fresh->status);
    $this->assertSame('two', $fresh->value);

    // Past the stale window the source is called during the fetch.
    $this->advanceTime(91);
    $this->newRequest();
    $this->assertSame(FetchStatus::Fetched, $this->get(['a'], $policy)['test:a']->status);
    $this->assertCount(3, $this->calls);
  }

  /**
   * Tests that only one worker refreshes an item.
   */
  public function testRefreshLockIsShared(): void {
    $policy = new CachePolicy(60, 30);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);
    $this->advanceTime(61);
    $this->newRequest();
    $this->get(['a'], $policy);

    // Another worker is already refreshing this item.
    $other = new DatabaseLockBackend($this->container->get('database'));
    $name = RemoteDataFetcher::refreshLockName($this->source->getSourceKey(), 'test:a');
    $this->assertTrue($other->acquire($name, 30));
    $this->assertSame(0, $this->fetcher->runRefreshes());
    $this->assertCount(1, $this->calls, 'No second refresh of the same item.');

    $other->release($name);
    $this->get(['a'], $policy);
    $this->assertSame(1, $this->fetcher->runRefreshes());
    $this->assertCount(2, $this->calls);
  }

  /**
   * Tests serving a stale answer when the source fails, within its window.
   */
  public function testStaleIfError(): void {
    $policy = new CachePolicy(60, 0, 300);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);

    $this->advanceTime(61);
    $this->newRequest();
    $this->failure = RemoteCallException::connection('Connection refused.');
    $result = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::StaleOnError, $result->status);
    $this->assertSame('one', $result->value);
    $this->assertSame(FailureReason::Connection, $result->reason);
    $this->assertSame(self::START, $result->storedAt, 'The result says how old the answer is.');

    // The circuit is open now (threshold 1): calls are skipped, and the
    // stale answer still covers them.
    $this->newRequest();
    $skipped = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::StaleOnError, $skipped->status);
    $this->assertSame(FailureReason::CircuitOpen, $skipped->reason);
    $this->assertCount(2, $this->calls);

    // Past the error window there is nothing left to serve.
    $this->advanceTime(300);
    $this->newRequest();
    $gone = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::Failed, $gone->status);
    $this->assertNull($gone->value);
  }

  /**
   * Tests that a zero lifetime with an error window means "always live".
   */
  public function testZeroTtlWithErrorWindow(): void {
    $policy = new CachePolicy(0, 0, 600);
    $this->values = ['a' => 'one'];
    $this->assertSame(FetchStatus::Fetched, $this->get(['a'], $policy)['test:a']->status);
    $this->newRequest();
    $this->values = ['a' => 'two'];
    $this->assertSame('two', $this->get(['a'], $policy)['test:a']->value, 'Every fetch asks the source.');
    $this->assertCount(2, $this->calls);

    $this->newRequest();
    $this->failure = RemoteCallException::connection('Connection refused.');
    $result = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::StaleOnError, $result->status);
    $this->assertSame('two', $result->value);
  }

  /**
   * Tests that network-only fetches never read the cache, but fill it.
   */
  public function testNetworkOnly(): void {
    $policy = new CachePolicy(300, 60, 600);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);
    $this->values = ['a' => 'two'];

    $live = $this->get(['a'], $policy, FetchMode::NetworkOnly)['test:a'];
    $this->assertSame(FetchStatus::Fetched, $live->status);
    $this->assertSame('two', $live->value, 'A fresh cached "one" was not used.');
    $this->assertCount(2, $this->calls);
    $this->assertSame('two', $this->get(['a'], $policy)['test:a']->value, 'Cache-first reads see what was fetched.');

    // A failure is a failure: never the stale answer.
    $this->newRequest();
    $this->failure = RemoteCallException::connection('Connection refused.');
    $failed = $this->get(['a'], $policy, FetchMode::NetworkOnly)['test:a'];
    $this->assertSame(FetchStatus::Failed, $failed->status);
    $this->assertNull($failed->value);
  }

  /**
   * Tests that an item missing from an answer fails alone and is not cached.
   */
  public function testMissingItem(): void {
    $this->values = ['a' => 'one'];
    $results = $this->get(['a', 'b'], new CachePolicy(60));
    $this->assertSame(FetchStatus::Fetched, $results['test:a']->status);
    $this->assertSame(FetchStatus::Failed, $results['test:b']->status);
    $this->assertSame(FailureReason::InvalidResponse, $results['test:b']->reason);

    $this->newRequest();
    $results = $this->get(['a', 'b'], new CachePolicy(60));
    $this->assertSame(FetchStatus::Cached, $results['test:a']->status);
    $this->assertSame([['a', 'b'], ['b']], $this->calls, 'Only the missing item is asked for again.');
  }

  /**
   * Tests batching and that results keep the order asked for.
   */
  public function testBatches(): void {
    $this->values = ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4', 'e' => '5'];
    $results = $this->get(['e', 'd', 'c', 'b', 'a'], new CachePolicy(60), FetchMode::CacheFirst, 2);
    $this->assertSame([['e', 'd'], ['c', 'b'], ['a']], $this->calls);
    $this->assertSame(['test:e', 'test:d', 'test:c', 'test:b', 'test:a'], array_keys($results));
    $this->assertSame(['5', '4', '3', '2', '1'], array_map(static fn (FetchResult $result): mixed => $result->value, array_values($results)));
  }

  /**
   * Tests that nothing is stored under a no-store policy.
   */
  public function testNoStore(): void {
    $this->values = ['a' => 'one'];
    $this->assertNull($this->get(['a'], CachePolicy::noStore())['test:a']->freshUntil);
    $this->newRequest();
    $this->assertSame(FetchStatus::Fetched, $this->get(['a'], CachePolicy::noStore())['test:a']->status);
    $this->assertCount(2, $this->calls);
  }

  /**
   * Tests that a background refresh that breaks never surfaces.
   */
  public function testBackgroundRefreshIsContained(): void {
    $policy = new CachePolicy(60, 30);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);
    $this->advanceTime(61);
    $this->newRequest();
    $this->get(['a'], $policy);

    $this->failure = new \TypeError('A bug in the source.');
    $this->assertSame(1, $this->fetcher->runRefreshes(), 'The refresh ran and failed quietly.');
    $health = $this->container->get('remote_data_cache.health')->get($this->source->getSourceKey());
    $this->assertSame('The remote call threw TypeError.', $health['last_detail']);
    $stale = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::Stale, $stale->status, 'The stale answer is still served.');
  }

  /**
   * Tests the lookups, cache hits and stale counters.
   */
  public function testStatistics(): void {
    $policy = new CachePolicy(60, 30, 300);
    $this->values = ['a' => 'one', 'b' => 'two'];
    $this->get(['a', 'b'], $policy);
    $this->advanceTime(61);
    $this->newRequest();
    $this->get(['a'], $policy);
    $this->fetcher->runRefreshes();
    $this->advanceTime(31);
    $this->newRequest();
    $this->failure = RemoteCallException::connection('Connection refused.');
    $this->get(['b'], $policy);
    $statistics = $this->container->get('remote_data_cache.statistics');
    $statistics->flush();
    $summary = $statistics->getSummary($this->source->getSourceKey(), self::START - 3600);
    $this->assertSame(4, $summary['lookups']);
    $this->assertSame(1, $summary['cache_hits']);
    $this->assertSame(2, $summary['stale'], 'One served while revalidating, one on error.');
    $this->assertSame(3, $summary['calls']);
    $this->assertSame(1, $summary['failures']);
  }

  /**
   * Tests that slow successes count against the breaker.
   *
   * A source answering just under its timeout holds workers like one that
   * times out. Its answers are used, but the breaker opens all the same.
   */
  public function testSlowCallsCountAsFailures(): void {
    $this->source = new TestSource(threshold: 2, cooldown: 60, slowMs: 10);
    $this->values = ['a' => 'one', 'b' => 'two'];
    $this->latency = 50_000;
    $result = $this->get(['a'], new CachePolicy(60))['test:a'];
    $this->assertSame(FetchStatus::Fetched, $result->status);
    $this->assertSame('one', $result->value, 'The slow answer is still used.');
    $breaker = $this->container->get('remote_data_cache.circuit_breaker');
    $this->assertSame(1, $breaker->getRecord($this->source)['failures']);
    $health = $this->container->get('remote_data_cache.health')->get($this->source->getSourceKey());
    $this->assertSame(FailureReason::Slow->value, $health['last_reason']);

    $this->newRequest();
    $this->get(['b'], new CachePolicy(60));
    $this->assertSame(CircuitState::Open, $breaker->getRecord($this->source)['state'], 'Two slow calls in a row open the circuit.');

    // A fast success resets the count, as for any other failure.
    $breaker->reset($this->source);
    $this->latency = 0;
    $this->values['c'] = 'three';
    $this->newRequest();
    $this->get(['c'], new CachePolicy(60));
    $this->assertSame(0, $breaker->getRecord($this->source)['failures']);
  }

  /**
   * Tests that one fetch stops calling batches once its budget is spent.
   */
  public function testTimeBudget(): void {
    $this->source = new TestSource(threshold: 10, budgetMs: 1);
    $this->values = ['a' => 'one', 'b' => 'two', 'c' => 'three'];
    $this->latency = 20_000;
    $results = $this->get(['a', 'b', 'c'], new CachePolicy(60), FetchMode::NetworkOnly, 1);
    $this->assertCount(1, $this->calls, 'The first batch spent the budget.');
    $this->assertSame(FetchStatus::Fetched, $results['test:a']->status);
    foreach (['test:b', 'test:c'] as $cid) {
      $this->assertSame(FetchStatus::Skipped, $results[$cid]->status);
      $this->assertSame(FailureReason::Budget, $results[$cid]->reason);
    }

    // The budget belongs to one fetch: the next one starts afresh.
    $results = $this->get(['b'], new CachePolicy(60), FetchMode::NetworkOnly, 1);
    $this->assertSame(FetchStatus::Fetched, $results['test:b']->status);
    $this->assertCount(2, $this->calls);
  }

  /**
   * Tests serving without stale-while-revalidate where it would block.
   *
   * On a server that cannot finish the response before kernel termination
   * (Apache mod_php), a refresh after the response would keep the visitor
   * waiting, so an expired answer is fetched at once instead, and the stale
   * one is kept for failures only.
   */
  public function testWithoutRefreshAfterResponse(): void {
    $this->setSetting('remote_data_cache_refresh_after_response', FALSE);
    $this->assertFalse(RemoteDataFetcher::canRefreshAfterResponse());
    $policy = new CachePolicy(60, 30, 300);
    $this->values = ['a' => 'one'];
    $this->get(['a'], $policy);
    $this->values = ['a' => 'two'];

    $this->advanceTime(61);
    $this->newRequest();
    $result = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::Fetched, $result->status);
    $this->assertSame('two', $result->value);
    $this->assertSame(0, $this->fetcher->pendingRefreshes(), 'Nothing waits for the end of the request.');

    // Within the window, a failing source still gets the stale answer.
    $this->advanceTime(61);
    $this->failure = RemoteCallException::timeout('Simulated timeout.');
    $this->newRequest();
    $result = $this->get(['a'], $policy)['test:a'];
    $this->assertSame(FetchStatus::StaleOnError, $result->status);
    $this->assertSame('two', $result->value);

    // The status report says why.
    $requirements = (new RemoteDataCacheRequirements())->runtime();
    $this->assertArrayHasKey('remote_data_cache_refresh', $requirements);
    $this->setSetting('remote_data_cache_refresh_after_response', TRUE);
    $this->assertSame([], (new RemoteDataCacheRequirements())->runtime());
  }

  /**
   * Fetches items from the test source.
   *
   * @param list<string> $ids
   *   The item IDs.
   * @param \Drupal\remote_data_cache\CachePolicy $policy
   *   The policy for every answer.
   * @param \Drupal\remote_data_cache\FetchMode $mode
   *   The mode.
   * @param int $batch_size
   *   The batch size.
   *
   * @return array<string, \Drupal\remote_data_cache\FetchResult>
   *   The results, keyed by cache ID ("test:" and the item ID).
   */
  protected function get(array $ids, CachePolicy $policy, FetchMode $mode = FetchMode::CacheFirst, int $batch_size = 50): array {
    $requests = [];
    foreach ($ids as $id) {
      $requests['test:' . $id] = $id;
    }
    return $this->fetcher->fetch(
      $this->source,
      $requests,
      function (array $chunk): array {
        $this->calls[] = array_values($chunk);
        if ($this->latency > 0) {
          // A slow source, not a wait for a condition: the call itself takes
          // this long, as an ERP near its timeout would.
          usleep($this->latency);
        }
        if ($this->failure !== NULL) {
          throw $this->failure;
        }
        $answers = [];
        foreach ($chunk as $cid => $id) {
          if (isset($this->values[$id])) {
            $answers[$cid] = $this->values[$id];
          }
        }
        return $answers;
      },
      static fn (mixed $answer, string $cid): CachePolicy => $policy,
      $mode,
      $batch_size,
    );
  }

}
