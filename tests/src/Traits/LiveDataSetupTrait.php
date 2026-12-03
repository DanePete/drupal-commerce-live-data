<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Traits;

use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Url;

/**
 * Builds a small made-up storefront with live providers.
 */
trait LiveDataSetupTrait {

  /**
   * Places the live formatters in the default variation display.
   *
   * @param array<string, mixed> $price_settings
   *   Live price formatter settings.
   * @param array<string, mixed> $availability_settings
   *   Live availability formatter settings.
   */
  protected function placeLiveFormatters(array $price_settings = [], array $availability_settings = []): void {
    $display = EntityViewDisplay::load('commerce_product_variation.default.default') ?? EntityViewDisplay::create([
      'targetEntityType' => 'commerce_product_variation',
      'bundle' => 'default',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->setComponent('price', [
      'type' => 'commerce_live_data_price',
      'label' => 'hidden',
      'settings' => $price_settings + ['show_catalog_price' => TRUE],
    ]);
    $display->setComponent('live_availability', [
      'type' => 'commerce_live_data_availability',
      'label' => 'hidden',
      'settings' => $availability_settings + ['show_total' => TRUE],
    ]);
    $display->save();
  }

  /**
   * Creates a published product with the given variations.
   *
   * @param string $title
   *   The product title.
   * @param array<string, string> $variations
   *   Catalog prices keyed by SKU.
   */
  protected function createLiveProduct(string $title, array $variations): ProductInterface {
    $entities = [];
    foreach ($variations as $sku => $price) {
      $variation = ProductVariation::create([
        'type' => 'default',
        'sku' => $sku,
        'title' => $title . ' ' . $sku,
        'price' => new Price($price, 'USD'),
        'status' => TRUE,
      ]);
      $variation->save();
      $entities[] = $variation;
    }
    $product = Product::create([
      'type' => 'default',
      'title' => $title,
      'stores' => [$this->store],
      'variations' => $entities,
      'status' => TRUE,
    ]);
    $product->save();
    return $product;
  }

  /**
   * Returns a product's first variation.
   */
  protected function firstVariation(ProductInterface $product): ProductVariationInterface {
    $variation = $product->getVariations()[0] ?? NULL;
    assert($variation instanceof ProductVariationInterface);
    return $variation;
  }

  /**
   * Creates the recording fake price provider.
   *
   * @param list<array{0: string, 1: string, 2?: string}> $prices
   *   Rows of SKU, amount and customer key.
   * @param array<string, mixed> $values
   *   Extra entity values.
   */
  protected function createFakePriceProvider(array $prices, array $values = []): PriceProvider {
    $rows = [];
    foreach ($prices as $row) {
      $rows[] = ['sku' => $row[0], 'amount' => $row[1], 'customer' => $row[2] ?? '', 'min_quantity' => '1'];
    }
    $provider = PriceProvider::create($values + [
      'id' => 'erp_prices',
      'label' => 'ERP prices',
      'plugin' => 'test_recording',
      'configuration' => [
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
   * Creates the recording fake availability provider and two locations.
   *
   * @param list<array{0: string, 1: string, 2: string}> $stock
   *   Rows of SKU, location code and quantity.
   */
  protected function createFakeAvailabilityProvider(array $stock): AvailabilityProvider {
    Location::create(['id' => 'north', 'label' => 'North DC', 'code' => 'N1', 'weight' => 0])->save();
    Location::create(['id' => 'south', 'label' => 'South branch', 'code' => 'S1', 'weight' => 1])->save();
    $rows = [];
    foreach ($stock as $row) {
      $rows[] = ['sku' => $row[0], 'location' => $row[1], 'quantity' => $row[2]];
    }
    $provider = AvailabilityProvider::create([
      'id' => 'erp_stock',
      'label' => 'ERP stock',
      'plugin' => 'test_recording',
      'configuration' => [
        'availability' => $rows,
        'backorderable' => [],
        'simulate' => 'none',
        'batch_size' => 50,
      ],
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Continues the test as an anonymous visitor, without a logout round trip.
   *
   * Commerce's WebDriver base class signs in an administrator. Core's
   * drupalLogout() presses the logout confirmation button and looks for the
   * login form at once; in a real browser the click returns before the
   * redirect has loaded, so on a busy machine it looked at the confirmation
   * page and failed ("name" not found). Dropping the browser's cookies ends
   * the session with nothing in flight, and the login page, loaded by a
   * navigation that waits for the page, proves the visitor is anonymous.
   */
  protected function continueAsAnonymous(): void {
    $this->getSession()->reset();
    $this->drupalResetSession();
    $this->drupalGet(Url::fromRoute('user.login'));
    $this->assertSession()->fieldExists('name');
    $this->assertSession()->fieldExists('pass');
  }

  /**
   * Returns the price fragment token the default formatter settings produce.
   */
  protected function priceToken(ProductVariationInterface $variation): string {
    return $variation->id() . '.p0s1';
  }

  /**
   * Returns the availability fragment token for the default settings.
   */
  protected function availabilityToken(ProductVariationInterface $variation): string {
    return $variation->id() . '.aq11t0m0';
  }

}
