<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Tests\SchemaCheckTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests config schema, validation, dependencies and dependency removal.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class ConfigIntegrityTest extends LiveDataKernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * Tests that every shipped and created config matches its schema.
   */
  public function testSchema(): void {
    $typed_config = $this->container->get('config.typed');
    $this->assertConfigSchemaByName('commerce_live_data.settings');
    $this->createPriceProvider([['SC-1', '1.00', 'C-1', '5']]);
    $this->createAvailabilityProvider([['SC-1', 'N1', '2.5']], [], ['SC-1']);
    Location::create(['id' => 'north', 'label' => 'North', 'code' => 'N1'])->save();
    PriceProvider::create([
      'id' => 'http_prices',
      'label' => 'HTTP prices',
      'plugin' => 'http_json',
      'configuration' => [
        'endpoint' => 'https://erp.example.test/prices',
        'auth_type' => 'none',
        'auth_key' => '',
        'auth_header' => 'X-Api-Key',
        'connect_timeout' => 1.0,
        'timeout' => 2.5,
        'max_response_bytes' => 1048576,
        'batch_size' => 50,
        'allow_private_network' => FALSE,
        'allow_http' => FALSE,
      ],
    ])->save();
    foreach ([
      'commerce_live_data.price_provider.erp_prices',
      'commerce_live_data.price_provider.http_prices',
      'commerce_live_data.availability_provider.erp_stock',
      'commerce_live_data.location.north',
    ] as $name) {
      $this->assertConfigSchema($typed_config, $name, $this->config($name)->get());
    }

    // The exported entity states the full policy, defaults included.
    $exported = $this->config('commerce_live_data.price_provider.erp_prices')->get();
    $this->assertSame(['positive' => 300, 'negative' => 120], $exported['ttl']);
    $this->assertSame(['threshold' => 5, 'cooldown' => 30, 'slow_ms' => 0, 'budget_ms' => 5000], $exported['circuit']);
    $this->assertSame([
      'failure_policy' => 'fallback',
      'keep_last_max_age' => 3600,
      'reuse_window' => 10,
      'placement_max_age' => 300,
      'block_checkout' => FALSE,
    ], $exported['transaction']);
    $this->assertSame(['allow_zero' => FALSE, 'round' => TRUE], $exported['answers']);
    $this->assertSame(['positive' => 60, 'negative' => 300], $this->config('commerce_live_data.availability_provider.erp_stock')->get('ttl'));
    $this->assertFalse($this->config('commerce_live_data.availability_provider.erp_stock')->get('varies_by_customer'));
  }

  /**
   * Tests that constraint violations are caught by validation.
   */
  public function testValidation(): void {
    $config = $this->config('commerce_live_data.settings');
    $typed = $this->container->get('config.typed')->createFromNameAndData('commerce_live_data.settings', [
      'fragments' => ['batch_size' => 500, 'client_timeout' => 0],
      'anonymous' => ['price_display' => 'everything'],
    ] + $config->get());
    $paths = [];
    foreach ($typed->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    $this->assertContains('fragments.batch_size', $paths);
    $this->assertContains('fragments.client_timeout', $paths);
    $this->assertContains('anonymous.price_display', $paths);
  }

  /**
   * Tests dependencies and what happens when a variation type is deleted.
   */
  public function testVariationTypeRemoval(): void {
    ProductVariationType::create(['id' => 'parts', 'label' => 'Parts', 'orderItemType' => 'default'])->save();
    ProductVariationType::create(['id' => 'tools', 'label' => 'Tools', 'orderItemType' => 'default'])->save();
    $both = $this->createPriceProvider([], ['id' => 'both', 'variation_types' => ['tools', 'parts']]);
    $only = $this->createPriceProvider([], ['id' => 'only', 'variation_types' => ['parts']]);
    $this->assertSame(['parts', 'tools'], $both->getVariationTypes());
    $this->assertContains('commerce_product.commerce_product_variation_type.parts', $both->getDependencies()['config']);
    $this->assertContains('commerce_live_data_test', $both->getDependencies()['module']);

    ProductVariationType::load('parts')?->delete();
    $both = PriceProvider::load('both');
    $only = PriceProvider::load('only');
    $this->assertInstanceOf(PriceProviderInterface::class, $both);
    $this->assertInstanceOf(PriceProviderInterface::class, $only);
    // The provider survives, without the deleted type.
    $this->assertSame(['tools'], $both->getVariationTypes());
    $this->assertTrue($both->status());
    // A provider left with no type would cover everything: disabled instead.
    $this->assertSame([], $only->getVariationTypes());
    $this->assertFalse($only->status());
  }

  /**
   * Tests the provider ordering by weight.
   */
  public function testWeightOrder(): void {
    $variation = $this->createVariation('SC-2', '10.00');
    $this->createPriceProvider([['SC-2', '1.00']], ['id' => 'second', 'weight' => 10]);
    $this->createPriceProvider([['SC-2', '2.00']], ['id' => 'first', 'weight' => -5]);
    $this->assertSame('first', $this->container->get('commerce_live_data.provider_repository')->getPriceProvider($variation)?->id());
    $this->assertNull($this->container->get('commerce_live_data.provider_repository')->getAvailabilityProvider($variation));
    $orphan = AvailabilityProvider::create([
      'id' => 'missing_plugin',
      'label' => 'Missing',
      'plugin' => 'no_such_plugin',
      'configuration' => [],
    ]);
    $this->assertFalse($orphan->hasValidPlugin());
    $this->assertSame([], $orphan->getPluginCollections(), 'A provider whose plugin is gone can still be loaded and saved.');
  }

}
