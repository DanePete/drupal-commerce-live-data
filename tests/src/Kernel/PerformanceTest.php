<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Controller\FragmentController;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\remote_data_cache\CachePolicy;
use Drupal\remote_data_cache\FetchStatus;
use Drupal\remote_data_cache\RemoteDataFetcher;
use Drupal\Tests\commerce_live_data\TestSource;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Measures the hot paths at listing and cart scale.
 *
 * Asserts what regresses deterministically: provider calls and database
 * queries. Timings depend on the machine; set CLD_PERF_REPORT to a file
 * path to have them written there as JSON (the best-in-class report quotes
 * a run on MariaDB). The remote data bin uses the database backend here,
 * as on a site without Redis or Memcache.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class PerformanceTest extends LiveDataKernelTestBase {

  /**
   * Items per fragment request: the default batch size.
   */
  protected const int ITEMS = 50;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * The variations, keyed by SKU.
   *
   * @var array<string, \Drupal\commerce_product\Entity\ProductVariationInterface>
   */
  protected array $variations = [];

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * Timings in milliseconds, keyed by measurement.
   *
   * @var array<string, float|int>
   */
  protected array $timings = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('cache.remote_data_cache')
      ->clearTag('cache.bin')
      ->addTag('cache.bin', ['default_backend' => 'cache.backend.database']);
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get('router.builder')->rebuild();
    $rows = [];
    for ($i = 1; $i <= self::ITEMS; $i++) {
      $sku = sprintf('PF-%03d', $i);
      $this->variations[$sku] = $this->createVariation($sku, '20.00');
      $rows[] = [$sku, sprintf('%d.50', 10 + $i)];
    }
    $this->createPriceProvider($rows, [
      'varies_by_customer' => FALSE,
      'stale' => ['while_revalidate' => 60, 'if_error' => 600],
      'circuit' => ['threshold' => 1, 'cooldown' => 300],
    ]);
    $this->customer = $this->createUser(['view commerce_product'], 'perf', FALSE, ['mail' => 'perf@example.test']);
    $this->container->get('current_user')->setAccount($this->customer);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $path = getenv('CLD_PERF_REPORT');
    if (is_string($path) && $path !== '' && $this->timings !== []) {
      $existing = is_file($path) ? (array) json_decode((string) file_get_contents($path), TRUE) : [];
      file_put_contents($path, json_encode($this->timings + $existing, JSON_PRETTY_PRINT));
    }
    parent::tearDown();
  }

  /**
   * Tests one fragment request for a 50-item listing, in every cache state.
   */
  public function testListingFragments(): void {
    $tokens = array_map(static fn (ProductVariationInterface $variation): string => FragmentToken::price((int) $variation->id(), FALSE, 'symbol', TRUE)->toString(), array_values($this->variations));

    // The first render in a process also builds the theme registry and
    // compiles the templates; measured apart from a plain cache miss.
    $first = $this->fragmentRequest($tokens);
    $this->assertStringContainsString('$60.50', $first['html']);
    $this->assertCount(1, CallRecorder::calls('price'));
    $this->assertCount(self::ITEMS, CallRecorder::calls('price')[0]['skus']);
    $this->timings['fragments_50_first_render_in_process_ms'] = $first['ms'];

    // Miss: one batched provider call for the whole listing.
    $this->newRequest();
    $this->container->get('cache_tags.invalidator')->invalidateTags([LiveDataCache::kindTag(ProviderKind::Price)]);
    $miss = $this->fragmentRequest($tokens);
    $this->assertCount(2, CallRecorder::calls('price'), 'One call for 50 items.');
    $this->assertSame(1, $miss['cache_writes'], 'One cache write for 50 answers.');
    $this->timings['fragments_50_miss_ms'] = $miss['ms'];
    $this->timings['fragments_50_miss_queries'] = $miss['queries'];

    // Warm: no call, one read of the remote data bin for all 50.
    $this->newRequest();
    $warm = $this->fragmentRequest($tokens);
    $this->assertCount(2, CallRecorder::calls('price'));
    $this->assertSame(1, $warm['cache_reads'], 'One multiple-get for the whole batch.');
    $this->timings['fragments_50_warm_ms'] = $warm['ms'];
    $this->timings['fragments_50_warm_queries'] = $warm['queries'];

    // Stale: still no call while the visitor waits; one batched refresh
    // after the response.
    $this->advanceTime(301);
    $this->newRequest();
    $stale = $this->fragmentRequest($tokens);
    $this->assertCount(2, CallRecorder::calls('price'), 'Nobody waited for the provider.');
    $fetcher = $this->container->get('remote_data_cache.fetcher');
    $started = hrtime(TRUE);
    $this->assertSame(self::ITEMS, $fetcher->runRefreshes());
    $this->timings['refresh_50_after_response_ms'] = $this->since($started);
    $this->assertCount(3, CallRecorder::calls('price'), 'The refresh was one batched call.');
    $this->timings['fragments_50_stale_ms'] = $stale['ms'];

    // Outage, past the revalidate window: the failed call is answered from
    // the error window, then the open circuit skips the provider.
    $this->advanceTime(361);
    $this->newRequest();
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $failing = $this->fragmentRequest($tokens);
    $this->assertStringContainsString('could not be refreshed', $failing['html']);
    $this->timings['fragments_50_first_failure_ms'] = $failing['ms'];
    $this->newRequest();
    $open = $this->fragmentRequest($tokens);
    $this->assertCount(4, CallRecorder::calls('price'), 'The open circuit skipped the provider.');
    $this->timings['fragments_50_circuit_open_ms'] = $open['ms'];

    // The counters are written once per request: one merge per source and
    // hour (a select and a write).
    $this->newRequest();
    $this->fragmentRequest($tokens);
    Database::startLog('cld_statistics');
    $this->container->get('remote_data_cache.statistics')->flush();
    $writes = count(Database::getLog('cld_statistics'));
    $this->assertLessThanOrEqual(2, $writes);
    $this->timings['statistics_flush_queries'] = $writes;
  }

  /**
   * Tests a cart refresh with 50 lines: one batched provider call.
   */
  public function testCartRefresh(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order_item');
    assert($storage instanceof OrderItemStorageInterface);
    $items = [];
    foreach ($this->variations as $variation) {
      $item = $storage->createFromPurchasableEntity($variation, ['quantity' => '2']);
      $item->save();
      $items[] = $item;
    }
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store,
      'uid' => $this->customer,
      'mail' => 'perf@example.test',
      'state' => 'draft',
      'order_items' => $items,
    ]);
    $order->save();
    CallRecorder::reset();

    $this->newRequest();
    $order = Order::load((string) $order->id());
    assert($order instanceof OrderInterface);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    Database::startLog('cld_cart');
    $started = hrtime(TRUE);
    $order->save();
    $this->timings['cart_refresh_50_lines_ms'] = $this->since($started);
    $this->timings['cart_refresh_50_lines_queries'] = count(Database::getLog('cld_cart'));

    $calls = CallRecorder::calls('price');
    $this->assertCount(1, $calls, 'Every line priced by one call.');
    $this->assertCount(self::ITEMS, $calls[0]['skus']);
    $this->assertSame('60.50', $order->getItems()[49]->getUnitPrice()?->getNumber());
  }

  /**
   * Tests the component's own overhead per lookup.
   */
  public function testFetcherOverhead(): void {
    $fetcher = $this->container->get('remote_data_cache.fetcher');
    assert($fetcher instanceof RemoteDataFetcher);
    $source = new TestSource();
    $policy = new CachePolicy(3600);
    $requests = [];
    for ($i = 0; $i < 100; $i++) {
      $requests['perf:' . $i] = $i;
    }
    $answer = static fn (array $batch): array => array_map(static fn (int $i): string => 'value ' . $i, $batch);
    $fetcher->fetch($source, $requests, $answer, static fn (): CachePolicy => $policy);

    // 100 single-item fetches, warm.
    Database::startLog('cld_single');
    $started = hrtime(TRUE);
    foreach (array_keys($requests) as $cid) {
      $result = $fetcher->fetch($source, [$cid => $requests[$cid]], $answer, static fn (): CachePolicy => $policy)[$cid];
      $this->assertSame(FetchStatus::Cached, $result->status);
    }
    $this->timings['fetch_single_warm_avg_ms'] = round($this->since($started) / 100, 3);
    $single = $this->countCacheQueries(Database::getLog('cld_single'));
    $this->assertSame(100, $single, 'One cache read per single-item fetch.');

    // One fetch of all 100, warm.
    Database::startLog('cld_batch');
    $started = hrtime(TRUE);
    $results = $fetcher->fetch($source, $requests, $answer, static fn (): CachePolicy => $policy);
    $this->timings['fetch_batch_100_warm_ms'] = $this->since($started);
    $this->assertSame(1, $this->countCacheQueries(Database::getLog('cld_batch')));
    $this->assertCount(100, array_filter($results, static fn ($result): bool => $result->status === FetchStatus::Cached));
  }

  /**
   * Requests and renders fragments as the endpoint does.
   *
   * @param list<string> $tokens
   *   The fragment tokens.
   *
   * @return array{html: string, ms: float, queries: int, cache_reads: int, cache_writes: int}
   *   The rendered HTML, the time taken, all queries, and remote bin reads
   *   and writes.
   */
  protected function fragmentRequest(array $tokens): array {
    $controller = FragmentController::create($this->container);
    Database::startLog('cld_fragments');
    $started = hrtime(TRUE);
    $build = $controller->fragments(Request::create('/commerce-live-data/fragments', 'GET', ['items' => implode(',', $tokens)]));
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $ms = $this->since($started);
    $log = Database::getLog('cld_fragments');
    return [
      'html' => $html,
      'ms' => $ms,
      'queries' => count($log),
      'cache_reads' => $this->countCacheQueries($log),
      'cache_writes' => $this->countCacheQueries($log, 'INSERT'),
    ];
  }

  /**
   * Counts the queries of one kind on the remote data cache bin in a log.
   *
   * @param array<int, array<string, mixed>> $log
   *   The query log.
   * @param string $verb
   *   SELECT for reads, INSERT for writes (an upsert starts with INSERT on
   *   every database core supports).
   */
  protected function countCacheQueries(array $log, string $verb = 'SELECT'): int {
    $count = 0;
    foreach ($log as $entry) {
      $query = ltrim((string) ($entry['query'] ?? ''));
      if (str_contains($query, 'cache_remote_data_cache') && stripos($query, $verb) === 0) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Returns the milliseconds since a hrtime() start.
   */
  protected function since(int|float $started): float {
    return round(((int) hrtime(TRUE) - (int) $started) / 1_000_000, 2);
  }

}
