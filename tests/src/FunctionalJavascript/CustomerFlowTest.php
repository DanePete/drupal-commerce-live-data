<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\FunctionalJavascript;

use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Tests\commerce\FunctionalJavascript\CommerceWebDriverTestBase;
use Drupal\Tests\commerce_live_data\Traits\LiveDataSetupTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the customer's way through the shop at a person's pace.
 *
 * Product page, add to cart, cart, checkout and placement, with every form
 * submitted straight after the last edit and waits only on what the person
 * would see appear.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class CustomerFlowTest extends CommerceWebDriverTestBase {

  use LiveDataSetupTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_product',
    'commerce_order',
    'commerce_cart',
    'commerce_checkout',
    'key',
    'commerce_live_data',
    'commerce_live_data_test',
  ];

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
    $this->placeBlock('system_messages_block');
    $this->placeLiveFormatters();
    // Show the quantity field next to the add to cart button.
    $display = EntityViewDisplay::load('commerce_product.default.default');
    $this->assertNotNull($display);
    $component = $display->getComponent('variations');
    $this->assertIsArray($component);
    $component['settings']['show_quantity'] = TRUE;
    $display->setComponent('variations', $component)->save();
    EntityFormDisplay::load('commerce_order_item.default.add_to_cart')
      ?->setComponent('quantity', ['type' => 'commerce_quantity', 'weight' => 1])
        ->save();

    $this->continueAsAnonymous();
    $this->customer = $this->drupalCreateUser(['view live stock quantities']);
    $this->product = $this->createLiveProduct('Widget', ['CF-1' => '40.00']);
    CallRecorder::reset();
  }

  /**
   * Tests product page, cart and checkout, with the ERP moving the price.
   */
  public function testProductToPlacedOrder(): void {
    $provider = $this->createFakePriceProvider([['CF-1', '31.17', (string) $this->customer->id()]]);
    // Check every live price again before the customer moves on.
    $provider->setPlacementMaxAge(0)->save();
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $this->assertNotNull($assert->waitForElement('css', '[data-commerce-live-data-slot="' . $this->priceToken($this->firstVariation($this->product)) . '"][aria-busy="false"]'));
    $this->assertStringContainsString('$31.17', $page->getText());

    // Type the quantity and press Add to cart at once.
    $page->fillField('quantity[0][value]', '2');
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('added to your cart'));

    $this->drupalGet('/cart');
    $this->assertTrue($assert->waitForText('$62.34'));
    // Change the quantity and press Checkout at once.
    $page->fillField('edit_quantity[0]', '3');
    $page->pressButton('Checkout');
    $this->assertNotNull($assert->waitForButton('Continue to review'));
    $this->assertTrue($assert->waitForText('$93.51'));

    // The customer sits on the checkout page while the ERP moves the price.
    $this->container->get('state')->set('commerce_live_data_test.price_override', ['CF-1' => '33.00']);
    $this->fillBilling();
    $page->pressButton('Continue to review');
    $this->assertTrue($assert->waitForText('Prices in your cart were updated. Please review your order before you continue.'));
    $this->assertTrue($assert->waitForText('$99.00'));
    $this->assertStringNotContainsString('$93.51', $page->getText());

    // The customer has seen the new price, and goes on.
    $page->pressButton('Continue to review');
    $this->assertNotNull($assert->waitForButton('Complete checkout'));
    $this->assertStringContainsString('$99.00', $page->getText());
    $page->pressButton('Complete checkout');
    $this->assertTrue($assert->waitForText('Your order number is'));

    $orders = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadByProperties(['uid' => $this->customer->id()]);
    $order = reset($orders);
    $this->assertInstanceOf(OrderInterface::class, $order);
    $this->assertSame('99', Calculator::trim((string) $order->getTotalPrice()?->getNumber()));
    $item = $order->getItems()[0];
    $this->assertSame('33', Calculator::trim((string) $item->getUnitPrice()?->getNumber()));
    $this->assertSame('3', Calculator::trim((string) $item->getQuantity()));
    $record = $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertIsArray($record);
    $this->assertSame('live', $record['source']);
    $this->assertSame(1, $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_sources']['live']);
  }

  /**
   * Tests that a checkout the provider cannot price is refused, then allowed.
   */
  public function testCheckoutRefusedWhileNotPricedLive(): void {
    $provider = $this->createFakePriceProvider([['CF-1', '31.17', (string) $this->customer->id()]]);
    $provider->setBlocksCheckoutWhenNotLive(TRUE)->save();
    $this->container->get('state')->set('commerce_live_data_test.price_failure', TRUE);
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $page->fillField('quantity[0][value]', '1');
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('added to your cart'));
    $this->drupalGet('/cart');
    // The provider is down, so the cart carries the catalog price.
    $this->assertTrue($assert->waitForText('$40.00'));
    $page->pressButton('Checkout');
    $this->assertNotNull($assert->waitForButton('Continue to review'));
    $this->fillBilling();
    $page->pressButton('Continue to review');
    $this->assertTrue($assert->waitForText('could not be confirmed just now. Please try again in a few minutes.'));
    $this->assertFalse($page->hasButton('Complete checkout'));

    // The provider recovers: the next press reprices the line and goes on.
    $this->container->get('state')->set('commerce_live_data_test.price_failure', FALSE);
    $this->container->get('state')->resetCache();
    // The failed calls opened the provider's circuit; staff close it, or the
    // customer waits out its cooldown.
    $this->container->get('remote_data_cache.circuit_breaker')->reset($provider);
    $page->pressButton('Continue to review');
    $this->assertTrue($assert->waitForText('Prices in your cart were updated. Please review your order before you continue.'));
    $this->assertStringContainsString('$31.17', $page->getText());
    $page->pressButton('Continue to review');
    $this->assertNotNull($assert->waitForButton('Complete checkout'));
    $this->assertStringContainsString('$31.17', $page->getText());
  }

  /**
   * Tests that a customer is told before paying a catalog price.
   *
   * With refusal off, an outage lets checkout go on at the catalog price,
   * which can differ from the customer's own; the steps say so.
   */
  public function testCatalogPriceNoticeWhileNotPricedLive(): void {
    $this->createFakePriceProvider([['CF-1', '31.17', (string) $this->customer->id()]]);
    $this->container->get('state')->set('commerce_live_data_test.price_failure', TRUE);
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();
    $notice = 'could not be confirmed just now, so it is shown at the catalog price';

    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $page->fillField('quantity[0][value]', '1');
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('added to your cart'));
    $this->drupalGet('/cart');
    $this->assertTrue($assert->waitForText('$40.00'));
    $page->pressButton('Checkout');
    $this->assertNotNull($assert->waitForButton('Continue to review'));
    $assert->pageTextContains($notice);
    $this->fillBilling();
    $page->pressButton('Continue to review');
    $this->assertNotNull($assert->waitForButton('Complete checkout'));
    $assert->pageTextContains($notice);
    $assert->pageTextContains('$40.00');
  }

  /**
   * Tests that stock enforcement answers in the add to cart form.
   */
  public function testStockEnforcementInTheAddToCartForm(): void {
    $this->createFakePriceProvider([['CF-1', '31.17', (string) $this->customer->id()]]);
    $availability = $this->createFakeAvailabilityProvider([['CF-1', 'N1', '5'], ['CF-1', 'S1', '0']]);
    $availability->setEnforcesAvailability(TRUE)->save();
    $page = $this->getSession()->getPage();
    $assert = $this->assertSession();

    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $this->assertTrue($assert->waitForText('5 available in total'));
    // More than the ERP holds: refused, and nothing enters the cart.
    $page->fillField('quantity[0][value]', '9');
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('Only 5 of'));
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadByProperties(['uid' => $this->customer->id()]));

    // Exactly what the ERP holds: added.
    $page->fillField('quantity[0][value]', '5');
    $page->pressButton('Add to cart');
    $this->assertTrue($assert->waitForText('added to your cart'));
    $orders = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadByProperties(['uid' => $this->customer->id()]);
    $order = reset($orders);
    $this->assertInstanceOf(OrderInterface::class, $order);
    $this->assertSame('5', Calculator::trim((string) $order->getItems()[0]->getQuantity()));
    $this->assertSame('155.85', Calculator::trim((string) $order->getTotalPrice()?->getNumber()));
  }

  /**
   * Fills the billing address, field by field, as a person would.
   */
  protected function fillBilling(): void {
    $page = $this->getSession()->getPage();
    $this->assertNotNull($this->assertSession()->waitForField('First name'));
    $page->fillField('First name', 'Olga');
    $page->fillField('Last name', 'Acme');
    $page->fillField('Street address', '1 Example Road');
    $page->fillField('City', 'Springfield');
    $page->selectFieldOption('State', 'CA');
    $page->fillField('Zip code', '94043');
  }

}
