<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the in-page placeholder strategy with and without BigPipe.
 *
 * BigPipe is optional: without it the lazy builder is rendered into the
 * page by core's regular placeholder handling; with it the fragment is
 * streamed after the page. Either way the signed-in customer sees their own
 * price from one provider call, and anonymous pages hold the cache-safe
 * slot.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class PlaceholderStrategyTest extends LiveDataBrowserTestBase {

  /**
   * The product.
   */
  protected ProductInterface $product;

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->placeLiveFormatters(['strategy' => 'placeholder'], ['strategy' => 'placeholder']);
    $this->drupalLogout();
    $this->customer = $this->drupalCreateUser(['view live stock quantities']);
    $this->product = $this->createLiveProduct('Widget', ['PH-1' => '40.00']);
    $this->createFakePriceProvider([['PH-1', '31.17', (string) $this->customer->id()]]);
    $this->createFakeAvailabilityProvider([['PH-1', 'N1', '5']]);
  }

  /**
   * Tests the strategy on a site without BigPipe.
   */
  public function testWithoutBigPipe(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('big_pipe'));
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextContains('css', '.commerce-live-data-price', '$31.17');
    $this->assertSession()->pageTextContains('North DC: 5 available');
    $this->assertSession()->elementNotExists('css', '[data-commerce-live-data-slot]');
    $this->assertCount(1, $this->providerCalls('price'));
    $this->assertAnonymousGetsSlot();
  }

  /**
   * Tests the strategy on a site with BigPipe.
   */
  public function testWithBigPipe(): void {
    $this->container->get('module_installer')->install(['big_pipe']);
    $this->rebuildContainer();
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    // Streamed by BigPipe (in its no-JavaScript mode for this browser, which
    // writes each fragment into the page as it is ready).
    $this->assertSession()->responseHeaderContains('Surrogate-Control', 'BigPipe/1.0');
    $this->assertSession()->elementTextContains('css', '.commerce-live-data-price', '$31.17');
    $this->assertSession()->elementNotExists('css', '[data-commerce-live-data-slot]');
    $this->assertCount(1, $this->providerCalls('price'));
    $this->assertAnonymousGetsSlot();
  }

  /**
   * Asserts that anonymous visitors get the cache-safe slot instead.
   */
  protected function assertAnonymousGetsSlot(): void {
    $this->drupalLogout();
    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'WEB')->save();
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->elementExists('css', '[data-commerce-live-data-slot]');
    $this->assertSession()->responseNotContains('31.17');
  }

}
