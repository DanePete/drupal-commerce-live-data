<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the real add to cart form prices fresh, never from a display.
 *
 * The kernel tests prove an order refresh is priced fresh. This one goes
 * through the form a customer uses, which prices the item itself before the
 * cart is refreshed, so it would catch a transaction misread as a display.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class AddToCartPricingTest extends LiveDataBrowserTestBase {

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
    $this->drupalLogout();
    $this->customer = $this->drupalCreateUser();
    $this->product = $this->createLiveProduct('Widget', ['AC-1' => '40.00']);
    $this->createFakePriceProvider([['AC-1', '31.00', (string) $this->customer->id()]], [
      'ttl' => ['positive' => 3600, 'negative' => 3600],
    ]);
  }

  /**
   * Tests that a price changed in the ERP is the one charged.
   */
  public function testFormChargesTheCurrentPrice(): void {
    $this->drupalLogin($this->customer);
    $token = $this->priceToken($this->firstVariation($this->product));
    $this->drupalGet($this->fragmentUrl([$token]));
    $this->assertSession()->responseContains('$31.00');

    // The ERP changes the price; the display cache still holds the old one
    // for an hour.
    $this->container->get('state')->set('commerce_live_data_test.price_override', ['AC-1' => '33.00']);
    $this->drupalGet($this->fragmentUrl([$token]));
    $this->assertSession()->responseContains('$31.00');
    $calls = count($this->providerCalls('price'));

    $this->drupalGet($this->product->toUrl());
    $this->submitForm([], 'Add to cart');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertGreaterThan($calls, count($this->providerCalls('price')), 'The form asked the provider.');
    $this->drupalGet('/cart');
    $this->assertSession()->pageTextContains('$33.00');
    $this->assertSession()->pageTextNotContains('$31.00');

    $orders = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadByProperties(['uid' => $this->customer->id()]);
    $order = reset($orders);
    $this->assertInstanceOf(OrderInterface::class, $order);
    $record = $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertIsArray($record);
    $this->assertSame('live', $record['source']);
    $this->assertSame('33', Calculator::trim((string) $record['amount']));
  }

}
