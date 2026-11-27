<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\LiveAvailabilityManager;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\CurrencySwitcher;
use Drupal\commerce_price\Price;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\remote_data_cache\CachePolicy;
use Drupal\remote_data_cache\RemoteDataCache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the separate cache lifetimes and per-customer cache separation.
 */
#[CoversClass(RemoteDataCache::class)]
#[CoversClass(LiveAvailabilityManager::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class CacheLifetimeTest extends LiveDataKernelTestBase {

  /**
   * Tests that an in-stock answer cannot outlive a real drop to zero.
   *
   * The positive TTL is short (60 s here) and the zero-stock TTL longer
   * (300 s): a cached "in stock" is re-checked after a minute, while a
   * cached "none left" is kept longer.
   */
  public function testInStockExpiresBeforeZeroStock(): void {
    $customer = $this->createCustomer('ruth');
    $in_stock = $this->createVariation('TTL-1', '10.00');
    $sold_out = $this->createVariation('TTL-2', '10.00');
    $this->createAvailabilityProvider([
      ['TTL-1', 'north', '5'],
      ['TTL-2', 'north', '0'],
    ], ['ttl' => ['positive' => 60, 'negative' => 300]]);
    $manager = $this->container->get('commerce_live_data.availability_manager');

    $first = $manager->lookup($in_stock, $customer, $this->store);
    $this->assertTrue($first->response?->isInStock());
    $this->assertSame(self::START + 60, $first->expiresAt);
    $this->assertSame(self::START + 300, $manager->lookup($sold_out, $customer, $this->store)->expiresAt);

    // The ERP's stock drops to zero; Drupal is not told.
    \Drupal::state()->set('commerce_live_data_test.stock_override', ['TTL-1' => ['north' => '0']]);
    $this->advanceTime(59);
    $this->newRequest();
    $cached = $manager->lookup($in_stock, $customer, $this->store);
    $this->assertSame(LookupSource::Cache, $cached->source);
    $this->assertTrue($cached->response?->isInStock(), 'Within the in-stock TTL the cached answer stands.');

    $this->advanceTime(2);
    $this->newRequest();
    $fresh = $manager->lookup($in_stock, $customer, $this->store);
    $this->assertSame(LookupSource::Provider, $fresh->source);
    $this->assertFalse($fresh->response?->isInStock(), 'After 61 s the real zero is seen.');
    // A zero is now cached with the longer lifetime.
    $this->assertSame(self::START + 61 + 300, $fresh->expiresAt);

    // The sold-out item is still answered from the cache at 299 s.
    $this->advanceTime(238);
    $this->newRequest();
    $this->assertSame(LookupSource::Cache, $manager->lookup($sold_out, $customer, $this->store)->source);
    $this->advanceTime(2);
    $this->newRequest();
    $this->assertSame(LookupSource::Provider, $manager->lookup($sold_out, $customer, $this->store)->source);
  }

  /**
   * Tests separate price lifetimes for "found" and "no price".
   */
  public function testPriceLifetimes(): void {
    $customer = $this->createCustomer('sam');
    $priced = $this->createVariation('TTL-3', '10.00');
    $unpriced = $this->createVariation('TTL-4', '10.00');
    $this->createPriceProvider([['TTL-3', '9.00']], ['ttl' => ['positive' => 300, 'negative' => 30]]);
    $prices = $this->container->get('commerce_live_data.price_manager');

    $found = $prices->lookup($priced, '1', $customer, $this->store, LookupPurpose::Display);
    $missing = $prices->lookup($unpriced, '1', $customer, $this->store, LookupPurpose::Display);
    $this->assertSame(LookupStatus::Found, $found->status);
    $this->assertSame(LookupStatus::NotFound, $missing->status);
    $this->assertSame(self::START + 300, $found->expiresAt);
    $this->assertSame(self::START + 30, $missing->expiresAt);
    $this->assertSame(300, $found->maxAge(self::START));

    $this->advanceTime(31);
    $this->newRequest();
    CallRecorder::reset();
    $this->assertSame(LookupSource::Cache, $prices->lookup($priced, '1', $customer, $this->store, LookupPurpose::Display)->source);
    $this->assertSame(LookupSource::Provider, $prices->lookup($unpriced, '1', $customer, $this->store, LookupPurpose::Display)->source);
    $this->assertCount(1, CallRecorder::calls('price'));
  }

  /**
   * Tests that a TTL of zero caches nothing.
   */
  public function testZeroTtlCachesNothing(): void {
    $customer = $this->createCustomer('tia');
    $variation = $this->createVariation('TTL-5', '10.00');
    $this->createPriceProvider([['TTL-5', '9.00']], ['ttl' => ['positive' => 0, 'negative' => 0]]);
    $prices = $this->container->get('commerce_live_data.price_manager');
    $lookup = $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display);
    $this->assertSame(0, $lookup->maxAge(self::START));
    $this->newRequest();
    $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display);
    $this->assertCount(2, CallRecorder::calls('price'));
  }

  /**
   * Tests that cached prices are kept per customer, and shared per key.
   */
  public function testCacheIsPerCustomerKey(): void {
    $alice = $this->createCustomer('alice');
    $bob = $this->createCustomer('bob');
    $variation = $this->createVariation('TTL-6', '10.00');
    $this->createPriceProvider([['TTL-6', '7.00', (string) $alice->id()], ['TTL-6', '9.00']]);
    $prices = $this->container->get('commerce_live_data.price_manager');

    $this->assertEquals(new Price('7.00', 'USD'), $prices->lookup($variation, '1', $alice, $this->store, LookupPurpose::Display)->price);
    $this->newRequest();
    // Bob is not served Alice's cached price.
    $this->assertEquals(new Price('9.00', 'USD'), $prices->lookup($variation, '1', $bob, $this->store, LookupPurpose::Display)->price);
    $this->newRequest();
    // Alice's second view is a cache hit.
    $again = $prices->lookup($variation, '1', $alice, $this->store, LookupPurpose::Display);
    $this->assertSame(LookupSource::Cache, $again->source);
    $this->assertEquals(new Price('7.00', 'USD'), $again->price);
    $this->assertCount(2, CallRecorder::calls('price'));

  }

  /**
   * Tests that customer keys never appear in cache IDs, only keyed hashes.
   */
  public function testCacheIdsHashCustomerKeys(): void {
    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'ACCT-SECRET-77')->save();
    $variation = $this->createVariation('TTL-8', '10.00');
    $this->createPriceProvider([['TTL-8', '9.00', 'ACCT-SECRET-77']]);
    $cid = $this->container->get('commerce_live_data.price_manager')->getLookupId($variation, '1', new AnonymousUserSession(), $this->store);
    $this->assertNotNull($cid);
    $this->assertStringNotContainsString('ACCT-SECRET-77', $cid);
    $hash = $this->container->get('commerce_live_data.customer_key_resolver')->hashCustomerKey('ACCT-SECRET-77');
    $this->assertStringContainsString($hash, $cid);
    $this->assertSame(22, strlen($hash));
    // The hash is keyed with the site's hash salt, so it differs from a
    // plain digest anyone could compute.
    $this->assertStringNotContainsString(substr(base64_encode(hash('sha256', 'ACCT-SECRET-77', TRUE)), 0, 10), $cid);
  }

  /**
   * Tests that invalidating a SKU's cache tag refreshes it.
   */
  public function testSkuTagInvalidation(): void {
    $customer = $this->createCustomer('uma');
    $variation = $this->createVariation('TTL-7', '10.00');
    $this->createPriceProvider([['TTL-7', '9.00']]);
    $prices = $this->container->get('commerce_live_data.price_manager');
    $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display);
    \Drupal::state()->set('commerce_live_data_test.price_override', ['TTL-7' => '8.50']);
    $this->container->get('cache_tags.invalidator')->invalidateTags([LiveDataCache::skuTag('TTL-7')]);
    $this->newRequest();
    $this->assertEquals(new Price('8.50', 'USD'), $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display)->price);
  }

  /**
   * Tests that entries expire by the current time in long-running processes.
   *
   * Cache backends compare expiry with the request start time; a queue
   * worker or Drush command running for an hour would otherwise keep using
   * a five-minute-old answer.
   */
  public function testExpiryUsesCurrentTimeNotRequestTime(): void {
    $cache = $this->container->get('remote_data_cache.cache');
    $cache->set('test:x', 'value', new CachePolicy(60));
    $this->assertArrayHasKey('test:x', $cache->getMultiple(['test:x']));
    $this->advanceTime(61);
    $this->assertSame([], $cache->getMultiple(['test:x']));
  }

  /**
   * Tests that the per-process memos expire in a long-running process.
   *
   * The reviewer's case: 5 in stock at the start of a queue worker, the ERP
   * drops to zero, an hour passes in the same process. Without expiring
   * memos the worker would still read 5, and prices from an hour ago.
   */
  public function testMemosExpireInOneProcess(): void {
    $customer = $this->createCustomer('paula');
    $variation = $this->createVariation('TTL-9', '10.00');
    $this->createAvailabilityProvider([['TTL-9', 'north', '5']], ['ttl' => ['positive' => 60, 'negative' => 300]]);
    $this->createPriceProvider([['TTL-9', '8.00']]);
    $availability = $this->container->get('commerce_live_data.availability_manager');
    $prices = $this->container->get('commerce_live_data.price_manager');
    $this->assertTrue($availability->lookup($variation, $customer, $this->store)->response?->isInStock());
    $this->assertEquals(new Price('8.00', 'USD'), $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display)->price);

    \Drupal::state()->set('commerce_live_data_test.stock_override', ['TTL-9' => ['north' => '0']]);
    \Drupal::state()->set('commerce_live_data_test.price_override', ['TTL-9' => '9.00']);
    // Within one request the memo answers: one page shows one figure.
    $this->assertTrue($availability->lookup($variation, $customer, $this->store)->response?->isInStock());

    // An hour later, with no new request in between.
    $this->advanceTime(3600);
    $this->assertFalse($availability->lookup($variation, $customer, $this->store)->response?->isInStock());
    $this->assertEquals(new Price('9.00', 'USD'), $prices->lookup($variation, '1', $customer, $this->store, LookupPurpose::Display)->price);
  }

  /**
   * Tests that resolved customer keys and currencies expire in one process.
   */
  public function testResolvedKeysExpireInOneProcess(): void {
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $customer = $this->createCustomer('ines');
    $currencies = $this->container->get('commerce_live_data.currency_resolver');
    $this->assertSame('USD', $currencies->getCurrencyCode($customer, $this->store));
    \Drupal::state()->set(CurrencySwitcher::KEY, [(string) $customer->id() => 'EUR']);
    $this->assertSame('USD', $currencies->getCurrencyCode($customer, $this->store), 'Resolved once per request.');
    $this->advanceTime(61);
    $this->assertSame('EUR', $currencies->getCurrencyCode($customer, $this->store));
  }

}
