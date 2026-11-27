<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\Resolver\LivePriceResolver;
use Drupal\commerce_price\Price;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cacheability the resolver adds to Commerce 4's price context.
 *
 * Commerce 4's context is cacheable, and its calculated formatters cache a
 * price by what the resolvers added to it. A live price that added nothing
 * would be cached per store only, and shown to the wrong customers. On
 * Commerce 3 the context carries no cacheability and the test is skipped.
 */
#[CoversClass(LivePriceResolver::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class PriceContextCacheabilityTest extends LiveDataKernelTestBase {

  /**
   * Tests that a live price adds its customer context, tags and lifetime.
   */
  public function testLivePriceAddsCacheability(): void {
    // Reflection, so static analysis on Commerce 3 does not call this dead.
    if (!(new \ReflectionClass(Context::class))->implementsInterface(RefinableCacheableDependencyInterface::class)) {
      $this->markTestSkipped('Commerce 3: the price context carries no cacheability.');
    }
    $customer = $this->createCustomer('omar');
    $variation = $this->createVariation('PC-1', '25.00');
    $this->createPriceProvider([['PC-1', '19.50']], ['ttl' => ['positive' => 120, 'negative' => 30]]);
    $context = new Context($customer, $this->store, NULL, [LivePriceResolver::CONTEXT_PURPOSE => 'display']);
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', $context);
    $this->assertEquals(new Price('19.50', 'USD'), $price);
    $cacheability = CacheableMetadata::createFromObject($context);
    $this->assertContains('commerce_live_data_customer', $cacheability->getCacheContexts());
    $this->assertContains(LiveDataCache::skuTag('PC-1'), $cacheability->getCacheTags());
    $this->assertSame(120, $cacheability->getCacheMaxAge());

    // A fallback is never cached.
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(121);
    $this->newRequest();
    $context = new Context($customer, $this->store, NULL, [LivePriceResolver::CONTEXT_PURPOSE => 'display']);
    $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', $context);
    $this->assertSame(0, CacheableMetadata::createFromObject($context)->getCacheMaxAge());
  }

}
