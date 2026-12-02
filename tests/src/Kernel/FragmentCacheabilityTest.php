<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\LocationsEvent;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\Render\FragmentBuilder;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AnonymousUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the markup and cache metadata of price and availability fragments.
 */
#[CoversClass(FragmentBuilder::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class FragmentCacheabilityTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

  /**
   * Tests a live price fragment's markup and metadata.
   */
  public function testLivePriceFragment(): void {
    $customer = $this->createCustomer('xena');
    $variation = $this->createVariation('FR-1', '25.00');
    $provider = $this->createPriceProvider([['FR-1', '19.50']], ['ttl' => ['positive' => 120, 'negative' => 30]]);
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', TRUE), $customer, $this->store);

    $cache = CacheableMetadata::createFromRenderArray($build);
    // Per customer, store and language.
    foreach (['commerce_live_data_customer', 'store', 'user.roles:anonymous', 'languages:language_interface'] as $context) {
      $this->assertContains($context, $cache->getCacheContexts());
    }
    $this->assertNotContains('user', $cache->getCacheContexts(), 'Shared by customers with the same key, not per user.');
    // The lifetime of the data shown.
    $this->assertSame(120, $cache->getCacheMaxAge());
    foreach ([
      'commerce_product_variation:' . $variation->id(),
      'config:commerce_live_data.price_provider.' . $provider->id(),
      'config:commerce_live_price_provider_list',
      LiveDataCache::skuTag('FR-1'),
      LiveDataCache::kindTag(ProviderKind::Price),
      'config:commerce_live_data.settings',
    ] as $tag) {
      $this->assertContains($tag, $cache->getCacheTags());
    }

    $html = $this->renderFragment($build);
    $this->assertStringContainsString('$19.50', $html);
    $this->assertStringContainsString('commerce-live-data-price--live', $html);
    // The catalog price, struck through, with a text label.
    $this->assertStringContainsString('<del>$25.00</del>', $html);
    $this->assertStringContainsString('Catalog price:', $html);

    // Time passes: the next render has less lifetime left.
    $this->advanceTime(100);
    $this->newRequest();
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', TRUE), $customer, $this->store);
    $this->assertSame(20, CacheableMetadata::createFromRenderArray($build)->getCacheMaxAge());
  }

  /**
   * Tests that a fallback fragment is never cached and says so.
   */
  public function testFallbackFragmentIsUncacheable(): void {
    $customer = $this->createCustomer('yuri');
    $variation = $this->createVariation('FR-2', '25.00');
    $this->createPriceProvider([['FR-2', '19.50']]);
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', FALSE), $customer, $this->store);
    $this->assertSame(0, CacheableMetadata::createFromRenderArray($build)->getCacheMaxAge());
    $html = $this->renderFragment($build);
    $this->assertStringContainsString('$25.00', $html);
    $this->assertStringContainsString('could not be checked just now', $html);
    $this->assertStringContainsString('commerce-live-data-price--unavailable', $html);
  }

  /**
   * Tests a fragment for a provider that does not vary by customer.
   */
  public function testSharedFragmentDoesNotVaryByCustomer(): void {
    $customer = $this->createCustomer('zoe');
    $variation = $this->createVariation('FR-3', '25.00');
    $this->createPriceProvider([['FR-3', '22.00']], ['varies_by_customer' => FALSE]);
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), TRUE, 'code', FALSE), $customer, $this->store);
    $this->assertNotContains('commerce_live_data_customer', CacheableMetadata::createFromRenderArray($build)->getCacheContexts());
    $this->assertStringContainsString('USD', $this->renderFragment($build));
    $this->assertStringContainsString('22', $this->renderFragment($build));
  }

  /**
   * Tests the anonymous login prompt.
   */
  public function testAnonymousLoginPrompt(): void {
    $this->container->get('router.builder')->rebuild();
    $this->config('commerce_live_data.settings')->set('anonymous.price_display', 'login')->save();
    $variation = $this->createVariation('FR-4', '25.00');
    $this->createPriceProvider([['FR-4', '22.00']]);
    $html = $this->renderFragment($this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', FALSE), new AnonymousUserSession(), $this->store));
    $this->assertStringContainsString('Log in to see your price', $html);
    $this->assertStringNotContainsString('$25.00', $html);
    $this->assertStringNotContainsString('$22.00', $html);
  }

  /**
   * Tests the availability fragment: rows, words, totals and metadata.
   */
  public function testAvailabilityFragment(): void {
    $customer = $this->createCustomer('abe');
    $variation = $this->createVariation('FR-5', '25.00');
    Location::create(['id' => 'north', 'label' => 'North <b>DC</b>', 'code' => 'N1', 'weight' => 0])->save();
    Location::create(['id' => 'south', 'label' => 'South branch', 'code' => 'S1', 'weight' => 1])->save();
    Location::create(['id' => 'east', 'label' => 'East branch', 'code' => 'E1', 'weight' => 2])->save();
    $this->createAvailabilityProvider([
      ['FR-5', 'N1', '120'],
      ['FR-5', 'S1', '3'],
      ['FR-5', 'E1', '0'],
      ['FR-5', 'HIDDEN', '999'],
    ], ['ttl' => ['positive' => 60, 'negative' => 300]]);
    $token = FragmentToken::availability((int) $variation->id(), 'status', FALSE, TRUE, 5, 0);
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, $token, $customer, $this->store);
    $cache = CacheableMetadata::createFromRenderArray($build);
    $this->assertSame(60, $cache->getCacheMaxAge());
    // Availability is shared, so no customer context without listeners.
    $this->assertNotContains('commerce_live_data_customer', $cache->getCacheContexts());
    $this->assertContains('config:commerce_live_data_location_list', $cache->getCacheTags());

    $html = $this->renderFragment($build);
    // Labels are escaped; states are words, not colors.
    $this->assertStringContainsString('North &lt;b&gt;DC&lt;/b&gt;', $html);
    $this->assertStringContainsString('In stock', $html);
    $this->assertStringContainsString('Low stock', $html);
    // Zero rows hidden; codes not configured are neither shown nor counted.
    $this->assertStringNotContainsString('East branch', $html);
    $this->assertStringNotContainsString('HIDDEN', $html);
    $this->assertStringContainsString('commerce-live-data-availability--in-stock', $html);

    // Quantity display with a total and a cap on rows.
    $this->newRequest();
    $token = FragmentToken::availability((int) $variation->id(), 'quantity', TRUE, TRUE, 0, 1);
    $html = $this->renderFragment($this->container->get('commerce_live_data.fragment_builder')->build($variation, $token, $customer, $this->store));
    $this->assertStringContainsString('120 available', $html);
    $this->assertStringContainsString('And 2 more locations.', $html);
    $this->assertStringContainsString('123 available in total', $html);
  }

  /**
   * Tests that a LOCATIONS subscriber makes availability vary by customer.
   */
  public function testLocationListenersVaryByCustomer(): void {
    $customer = $this->createCustomer('bea');
    $variation = $this->createVariation('FR-6', '25.00');
    Location::create(['id' => 'north', 'label' => 'North DC', 'code' => 'N1'])->save();
    Location::create(['id' => 'south', 'label' => 'South branch', 'code' => 'S1'])->save();
    $this->createAvailabilityProvider([['FR-6', 'N1', '5'], ['FR-6', 'S1', '7']]);
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::LOCATIONS, static function (LocationsEvent $event): void {
      // This customer buys from the south branch only.
      $event->setLocations(array_filter($event->getLocations(), static fn ($location): bool => $location->code === 'S1'));
    });
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::availability((int) $variation->id(), 'quantity', TRUE, FALSE, 0, 0), $customer, $this->store);
    $this->assertContains('commerce_live_data_customer', CacheableMetadata::createFromRenderArray($build)->getCacheContexts());
    $html = $this->renderFragment($build);
    $this->assertStringContainsString('South branch', $html);
    $this->assertStringNotContainsString('North DC', $html);
  }

  /**
   * Tests availability at numeric location codes, such as warehouse numbers.
   */
  public function testNumericLocationCodes(): void {
    $customer = $this->createUser(['view live stock quantities'], 'dag', FALSE, ['mail' => 'dag@example.test']);
    $variation = $this->createVariation('FR-9', '25.00');
    $this->createAvailabilityProvider([['FR-9', '10', '3'], ['FR-9', '20', '2']]);
    $token = FragmentToken::availability((int) $variation->id(), 'quantity', TRUE, TRUE, 0, 0);
    $builder = $this->container->get('commerce_live_data.fragment_builder');

    // No locations defined: every reported code counts.
    $html = $this->renderFragment($builder->build($variation, $token, $customer, $this->store));
    $this->assertStringContainsString('commerce-live-data-availability--in-stock', $html);
    $this->assertStringContainsString('5 available in total', $html);
    $this->assertStringNotContainsString('Out of stock.', $html);

    // Locations defined by their numeric codes.
    Location::create(['id' => 'warehouse_10', 'label' => 'Warehouse 10', 'code' => '10'])->save();
    $this->newRequest();
    $build = $builder->build($variation, $token, $customer, $this->store);
    $html = $this->renderFragment($build);
    $this->assertStringContainsString('commerce-live-data-availability--in-stock', $html);
    $this->assertStringContainsString('3 available in total', $html);
    $this->assertSame('3', $build['#live_data']['total']);
  }

  /**
   * Tests availability when the provider fails and when no locations exist.
   */
  public function testAvailabilityStates(): void {
    $customer = $this->createCustomer('cal');
    $variation = $this->createVariation('FR-7', '25.00');
    $this->createAvailabilityProvider([['FR-7', 'Z9', '4']], [], ['FR-7']);
    $token = FragmentToken::availability((int) $variation->id(), 'quantity', TRUE, FALSE, 0, 0);
    // No locations defined: every reported code is shown, as its code.
    $html = $this->renderFragment($this->container->get('commerce_live_data.fragment_builder')->build($variation, $token, $customer, $this->store));
    $this->assertStringContainsString('Z9', $html);
    $this->assertStringContainsString('4 available', $html);

    $this->newRequest();
    \Drupal::state()->set('commerce_live_data_test.stock_override', ['FR-7' => ['Z9' => '0']]);
    $this->container->get('cache_tags.invalidator')->invalidateTags([LiveDataCache::skuTag('FR-7')]);
    $html = $this->renderFragment($this->container->get('commerce_live_data.fragment_builder')->build($variation, $token, $customer, $this->store));
    $this->assertStringContainsString('Out of stock', $html);

    $this->newRequest();
    \Drupal::state()->set('commerce_live_data_test.stock_failure', TRUE);
    $this->container->get('cache_tags.invalidator')->invalidateTags([LiveDataCache::skuTag('FR-7')]);
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, $token, $customer, $this->store);
    $this->assertSame(0, CacheableMetadata::createFromRenderArray($build)->getCacheMaxAge());
    $this->assertStringContainsString('could not be checked just now', $this->renderFragment($build));
  }

  /**
   * Renders a render array to a string.
   *
   * @param array<string, mixed> $build
   *   The render array.
   */
  protected function renderFragment(array $build): string {
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
