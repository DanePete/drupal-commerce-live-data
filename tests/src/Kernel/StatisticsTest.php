<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\LookupPurpose;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\Hook\RemoteDataCacheHooks;
use Drupal\remote_data_cache\Statistics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the hourly counters behind the status page.
 */
#[CoversClass(Statistics::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class StatisticsTest extends LiveDataKernelTestBase {

  /**
   * Tests lookups, cache hits, calls, failures and fallbacks.
   */
  public function testCounters(): void {
    $customer = $this->createCustomer('gus');
    $priced = $this->createVariation('ST-1', '10.00');
    $unpriced = $this->createVariation('ST-2', '10.00');
    $provider = $this->createPriceProvider([['ST-1', '9.00']]);
    $prices = $this->container->get('commerce_live_data.price_manager');

    // Two misses fetched in one call, then two cache hits.
    $prices->prefetch([[$priced, '1', $customer, $this->store], [$unpriced, '1', $customer, $this->store]], LookupPurpose::Display);
    $this->newRequest();
    $prices->lookup($priced, '1', $customer, $this->store, LookupPurpose::Display);
    $prices->lookup($unpriced, '1', $customer, $this->store, LookupPurpose::Display);
    // One failed call.
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(600);
    $this->newRequest();
    $prices->lookup($priced, '1', $customer, $this->store, LookupPurpose::Display);
    $this->newRequest();

    $summary = $this->container->get('remote_data_cache.statistics')->getSummary($provider->getSourceKey(), self::START - 3600);
    $this->assertSame(5, $summary['lookups']);
    $this->assertSame(2, $summary['cache_hits']);
    $this->assertSame(1, $summary['not_found']);
    $this->assertSame(2, $summary['calls']);
    $this->assertSame(1, $summary['failures']);
    $this->assertSame(0, $summary['timeouts']);
    $this->assertSame(1, $summary['fallbacks']);
    $this->assertSame(0.4, $summary['hit_rate']);
    $this->assertLessThanOrEqual(100, $summary['latency_p95'], 'Fast local calls fall in the first bucket.');
    $this->assertLessThanOrEqual($summary['latency_max'], $summary['latency_p95'], 'No percentile is above the slowest call.');
  }

  /**
   * Tests that nothing is written when statistics are off.
   */
  public function testDisabled(): void {
    $this->config('remote_data_cache.settings')->set('statistics.enabled', FALSE)->save();
    $customer = $this->createCustomer('hal');
    $variation = $this->createVariation('ST-3', '10.00');
    $provider = $this->createPriceProvider([['ST-3', '9.00']]);
    $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display);
    $this->newRequest();
    $this->assertSame(0, (int) \Drupal::database()->select(Statistics::TABLE)->countQuery()->execute()?->fetchField());
    $this->assertNull($this->container->get('remote_data_cache.statistics')->getSummary($provider->getSourceKey(), 0)['hit_rate']);
  }

  /**
   * Tests percentiles from the latency histogram.
   */
  public function testPercentiles(): void {
    $statistics = $this->container->get('remote_data_cache.statistics');
    $provider = $this->createPriceProvider([]);
    foreach ([20, 40, 60, 80, 120, 300, 700, 1500, 3000, 4200] as $milliseconds) {
      $statistics->recordLatency($provider, $milliseconds);
    }
    $statistics->increment($provider, 'calls', 10);
    $statistics->flush();
    $summary = $statistics->getSummary($provider->getSourceKey(), self::START - 1);
    $this->assertSame(250, $summary['latency_p50']);
    $this->assertSame(4200, $summary['latency_p95'], 'The open-ended bucket reports the maximum.');
    $this->assertSame(4200, $summary['latency_max']);
    $this->assertSame(1002, $summary['latency_avg']);

    // Percentiles never exceed the slowest call, even inside one bucket.
    $fast = $this->createPriceProvider([], ['id' => 'erp_fast', 'label' => 'Fast ERP']);
    foreach ([3, 9] as $milliseconds) {
      $statistics->recordLatency($fast, $milliseconds);
    }
    $statistics->increment($fast, 'calls', 2);
    $statistics->flush();
    $quick = $statistics->getSummary($fast->getSourceKey(), self::START - 1);
    $this->assertSame(9, $quick['latency_max']);
    $this->assertSame(9, $quick['latency_p50'], 'Two calls of 3 and 9 ms: the median bound is the slowest call, not the bucket\'s 100 ms.');
    $this->assertSame(9, $quick['latency_p95']);

    // A second flush in the same hour adds up, and keeps the larger maximum.
    $statistics->recordLatency($provider, 50);
    $statistics->increment($provider, 'calls');
    $statistics->flush();
    $summary = $statistics->getSummary($provider->getSourceKey(), self::START - 1);
    $this->assertSame(11, $summary['calls']);
    $this->assertSame(4200, $summary['latency_max']);
  }

  /**
   * Tests that cron purges rows past the retention.
   */
  public function testCronPurgesOldRows(): void {
    $statistics = $this->container->get('remote_data_cache.statistics');
    $provider = $this->createPriceProvider([]);
    $statistics->increment($provider, 'lookups');
    $statistics->flush();
    $this->advanceTime(8 * 86400);
    $statistics->increment($provider, 'lookups');
    $statistics->flush();
    $count = static fn (): int => (int) \Drupal::database()->select(Statistics::TABLE)->countQuery()->execute()?->fetchField();
    $this->assertSame(2, $count());
    $hooks = $this->container->get(RemoteDataCacheHooks::class);
    $this->assertInstanceOf(RemoteDataCacheHooks::class, $hooks);
    $hooks->cron();
    $this->assertSame(1, $count(), 'Only the row within 7 days is kept.');
  }

  /**
   * Tests that deleting a provider removes its state.
   */
  public function testDeletingProviderRemovesState(): void {
    $provider = $this->createPriceProvider([]);
    $key = $provider->getSourceKey();
    $statistics = $this->container->get('remote_data_cache.statistics');
    $statistics->increment($provider, 'lookups');
    $statistics->flush();
    $this->container->get('remote_data_cache.circuit_breaker')->recordFailure($provider);
    $this->container->get('remote_data_cache.health')->recordFailure($provider, FailureReason::Timeout, 'Timed out.', 1000);
    $provider->delete();
    $this->assertSame(0, (int) \Drupal::database()->select(Statistics::TABLE)->countQuery()->execute()?->fetchField());
    $this->assertNull(\Drupal::keyValue('remote_data_cache.circuit')->get($key));
    $this->assertNull(\Drupal::keyValue('remote_data_cache.health')->get($key));
  }

}
