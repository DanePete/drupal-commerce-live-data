<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests anonymous product pages against the internal page cache.
 *
 * The page cache serves anonymous pages without running Drupal, and a miss
 * renders the page on the visitor's critical path. With this module's
 * formatters that render makes no provider call and the page is cached; an
 * inline live price (Commerce's calculated formatter) keeps the page out of
 * the cache, because the page cache would ignore its lifetime.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class PageCacheTest extends LiveDataBrowserTestBase {

  /**
   * The product.
   */
  protected ProductInterface $product;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogout();
    $this->product = $this->createLiveProduct('Widget', ['PC-1' => '40.00']);
    // Shared prices, so anonymous visitors are priced live too.
    $this->createFakePriceProvider([['PC-1', '31.00']], ['varies_by_customer' => FALSE]);
  }

  /**
   * Tests that a page of placeholders makes no call and is page cached.
   */
  public function testPlaceholderPageIsCached(): void {
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementExists('css', '[data-commerce-live-data-slot]');
    $this->assertSame([], $this->providerCalls('price'), 'Rendering the page did not call the provider.');

    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSame([], $this->providerCalls('price'));
  }

  /**
   * Tests that an inline live price keeps the page out of the page cache.
   */
  public function testInlineLivePriceIsNotCached(): void {
    EntityViewDisplay::load('commerce_product_variation.default.default')
      ?->setComponent('price', ['type' => 'commerce_price_calculated', 'settings' => []])
        ->save();
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('$31.00');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'UNCACHEABLE (response policy)');

    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Cache', 'HIT');
    $this->assertSession()->pageTextContains('$31.00');
    $this->assertCount(1, $this->providerCalls('price'), 'The second view was answered from the live data cache.');
  }

}
