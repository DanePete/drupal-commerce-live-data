<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\commerce_cart\Kernel\CartKernelTestBase;
use Drupal\Tests\commerce_live_data\TestTime;
use Drupal\user\UserInterface;

/**
 * Shared setup for Commerce Live Data kernel tests.
 */
abstract class LiveDataKernelTestBase extends CartKernelTestBase {

  /**
   * The clock start: a fixed, made-up moment.
   */
  protected const int START = 1_893_456_000;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'key',
    'remote_data_cache',
    'commerce_live_data',
    'commerce_live_data_test',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(TestTime::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // The whole test, installation included, runs at START, so that no cache
    // item is written or invalidated by the real clock: the tests pass on any
    // date, not only before START.
    TestTime::$now = self::START;
    TestTime::$requestTime = self::START;
    parent::setUp();
    // The render cache works out expiry from the request's own REQUEST_TIME.
    $request = $this->container->get('request_stack')->getMainRequest();
    $request?->server->set('REQUEST_TIME', self::START);
    $request?->server->set('REQUEST_TIME_FLOAT', (float) self::START);
    $this->installSchema('remote_data_cache', ['remote_data_cache_stats']);
    $this->installConfig(['remote_data_cache', 'commerce_live_data']);
    CallRecorder::reset();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    TestTime::$now = NULL;
    TestTime::$requestTime = NULL;
    parent::tearDown();
  }

  /**
   * Creates a published product with one variation.
   */
  protected function createVariation(string $sku, string $price = '10.00', string $type = 'default'): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => $type,
      'sku' => $sku,
      'title' => 'Widget ' . $sku,
      'price' => new Price($price, 'USD'),
      'status' => TRUE,
    ]);
    $variation->save();
    Product::create([
      'type' => 'default',
      'title' => 'Product ' . $sku,
      'stores' => [$this->store],
      'variations' => [$variation],
      'status' => TRUE,
    ])->save();
    $reloaded = ProductVariation::load($variation->id());
    assert($reloaded instanceof ProductVariationInterface);
    return $reloaded;
  }

  /**
   * Creates an enabled price provider using the recording fake.
   *
   * @param list<array{0: string, 1: string, 2?: string, 3?: string}> $prices
   *   Rows of SKU, amount, customer key ('' for everyone), minimum quantity.
   * @param array<string, mixed> $values
   *   Extra entity values.
   * @param string $plugin
   *   The plugin ID.
   */
  protected function createPriceProvider(array $prices, array $values = [], string $plugin = 'test_recording'): PriceProvider {
    $rows = [];
    foreach ($prices as $row) {
      $rows[] = [
        'sku' => $row[0],
        'amount' => $row[1],
        'customer' => $row[2] ?? '',
        'min_quantity' => $row[3] ?? '1',
      ];
    }
    // Stale windows are off unless a test turns them on, so lifetime tests
    // see exact expiries.
    $provider = PriceProvider::create($values + [
      'id' => 'erp_prices',
      'label' => 'ERP prices',
      'plugin' => $plugin,
      'stale' => ['while_revalidate' => 0, 'if_error' => 0],
      'configuration' => $plugin === 'test_broken' ? [] : [
        'currency_code' => 'USD',
        'prices' => $rows,
        'simulate' => 'none',
        'batch_size' => 50,
      ],
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Creates an enabled availability provider using the recording fake.
   *
   * @param list<array{0: string, 1: string, 2: string}> $stock
   *   Rows of SKU, location code, quantity.
   * @param array<string, mixed> $values
   *   Extra entity values.
   * @param string[] $backorderable
   *   Backorderable SKUs.
   */
  protected function createAvailabilityProvider(array $stock, array $values = [], array $backorderable = []): AvailabilityProvider {
    $rows = [];
    foreach ($stock as $row) {
      $rows[] = ['sku' => $row[0], 'location' => $row[1], 'quantity' => $row[2]];
    }
    $provider = AvailabilityProvider::create($values + [
      'id' => 'erp_stock',
      'label' => 'ERP stock',
      'plugin' => 'test_recording',
      'stale' => ['while_revalidate' => 0, 'if_error' => 0],
      'configuration' => [
        'availability' => $rows,
        'backorderable' => $backorderable,
        'simulate' => 'none',
        'batch_size' => 50,
      ],
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Creates a customer account.
   */
  protected function createCustomer(string $name): UserInterface {
    return $this->createUser([], $name, FALSE, ['mail' => $name . '@example.test']);
  }

  /**
   * Moves the test clock forward.
   */
  protected function advanceTime(int $seconds): void {
    TestTime::$now = (TestTime::$now ?? self::START) + $seconds;
  }

  /**
   * Ends the request and forgets everything kept in memory.
   *
   * Like kernel termination, it first runs the refreshes queued for after
   * the response.
   */
  protected function newRequest(): void {
    $this->container->get('remote_data_cache.fetcher')->runRefreshes();
    $this->container->get('commerce_live_data.price_manager')->reset();
    $this->container->get('commerce_live_data.availability_manager')->reset();
    $this->container->get('commerce_live_data.customer_key_resolver')->reset();
    $this->container->get('commerce_live_data.currency_resolver')->reset();
    $this->container->get('remote_data_cache.invoker')->reset();
    $this->container->get('commerce_live_data.provider_repository')->reset();
    $this->container->get('commerce_live_data.location_repository')->reset();
    $this->container->get('remote_data_cache.statistics')->flush();
    $this->container->get('entity_type.manager')->getStorage('commerce_live_price_provider')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('commerce_live_stock_provider')->resetCache();
  }

}
