<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\Checkout\CheckoutGuard;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the price checks made before the customer pays.
 *
 * Commerce does not refresh an order while it is locked for payment, so a
 * cart that sat in checkout would be charged its old prices.
 */
#[CoversClass(CheckoutGuard::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class CheckoutGuardTest extends LiveDataKernelTestBase {

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->customer = $this->createCustomer('lena');
    $this->container->get('current_user')->setAccount($this->customer);
  }

  /**
   * Tests that old prices are checked, and a change stops checkout.
   */
  public function testOldPricesAreCheckedBeforePayment(): void {
    $variation = $this->createVariation('CG-1', '100.00');
    $this->createPriceProvider([['CG-1', '80.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $guard = $this->container->get('commerce_live_data.checkout_guard');

    // Fresh prices: nothing to check, nothing asked of the provider.
    CallRecorder::reset();
    $this->assertSame([], $guard->validate($this->reloadOrder($cart)));
    $this->assertSame([], CallRecorder::calls('price'));

    // An hour on the payment step, and the ERP's price moved.
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();
    \Drupal::state()->set('commerce_live_data_test.price_override', ['CG-1' => '95.00']);
    $this->advanceTime(3600);
    $this->newRequest();
    $messages = $guard->validate($this->reloadOrder($cart));
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('Prices in your cart were updated', (string) $messages[0]);
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('95.00', 'USD'), $order->getItems()[0]->getUnitPrice(), 'The customer pays the current price.');

    // Submitting again goes ahead.
    $this->newRequest();
    $this->assertSame([], $guard->validate($order));
  }

  /**
   * Tests that an unchanged old price lets checkout continue.
   */
  public function testUnchangedPriceContinues(): void {
    $variation = $this->createVariation('CG-2', '100.00');
    $this->createPriceProvider([['CG-2', '80.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    // Locked, as on the payment step: loading it does not refresh it.
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();
    $this->advanceTime(3600);
    $this->newRequest();
    CallRecorder::reset();
    $this->assertSame([], $this->container->get('commerce_live_data.checkout_guard')->validate($this->reloadOrder($cart)));
    $this->assertCount(1, CallRecorder::calls('price'), 'The old price was checked.');
  }

  /**
   * Tests that a maximum age of zero checks a price fetched this second.
   *
   * Timestamps are whole seconds: compared with "older than 0", a customer
   * who moved on within the second of the last fetch skipped the check.
   */
  public function testZeroMaxAgeChecksEveryTime(): void {
    $variation = $this->createVariation('CG-0', '100.00');
    $provider = $this->createPriceProvider([['CG-0', '80.00']]);
    $provider->setPlacementMaxAge(0)->save();
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();

    // The ERP moves the price within the same second; no time passes.
    \Drupal::state()->set('commerce_live_data_test.price_override', ['CG-0' => '85.00']);
    $this->newRequest();
    CallRecorder::reset();
    $messages = $this->container->get('commerce_live_data.checkout_guard')->validate($this->reloadOrder($cart));
    $this->assertCount(1, CallRecorder::calls('price'), 'The price was asked again.');
    $this->assertCount(1, $messages);
    $this->assertEquals(new Price('85.00', 'USD'), $this->reloadOrder($cart)->getItems()[0]->getUnitPrice());

    // The customer has seen the new price and goes on: asked again, the
    // provider gives the same price, which the database returned written
    // differently (85.000000), so nothing stops them.
    $this->newRequest();
    CallRecorder::reset();
    $this->assertSame([], $this->container->get('commerce_live_data.checkout_guard')->validate($this->reloadOrder($cart)));
    $this->assertCount(1, CallRecorder::calls('price'), 'The price was asked again.');

    // The boundaries, for zero and for a window.
    $now = 1_800_000_000;
    $this->assertTrue($provider->isPlacementCheckDue($now, $now));
    $provider->setPlacementMaxAge(300);
    $this->assertFalse($provider->isPlacementCheckDue($now, $now));
    $this->assertFalse($provider->isPlacementCheckDue($now - 300, $now), 'A price exactly as old as the window is still fresh.');
    $this->assertTrue($provider->isPlacementCheckDue($now - 301, $now));
  }

  /**
   * Tests refusing checkout while a line is not priced live.
   */
  public function testRefuseCheckoutWhileNotLive(): void {
    $variation = $this->createVariation('CG-3', '100.00');
    $provider = $this->createPriceProvider([['CG-3', '80.00']]);
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $this->assertSame('fallback', $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $guard = $this->container->get('commerce_live_data.checkout_guard');

    // By default the sale goes ahead, flagged for review at placement.
    $this->assertSame([], $guard->validate($order));

    $provider->setBlocksCheckoutWhenNotLive(TRUE)->save();
    // Locked, as on the payment step, so loading it never refreshes it and
    // only the guard's own repricing is under test.
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();
    $this->newRequest();
    $messages = $guard->validate($this->reloadOrder($cart));
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('could not be confirmed just now', (string) $messages[0]);

    // The provider recovers: the very next attempt reprices the line and
    // goes ahead, with no wait for the order's scheduled refresh.
    \Drupal::state()->set('commerce_live_data_test.price_failure', FALSE);
    $this->newRequest();
    $messages = $guard->validate($this->reloadOrder($cart));
    $this->assertCount(1, $messages, 'The customer is told the price changed.');
    $this->assertStringContainsString('Prices in your cart were updated', (string) $messages[0]);
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('80.00', 'USD'), $order->getItems()[0]->getUnitPrice());
    $this->assertSame('live', $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $this->newRequest();
    $this->assertSame([], $guard->validate($order), 'The next attempt goes ahead.');
  }

  /**
   * Reloads an order and its items from storage.
   */
  protected function reloadOrder(OrderInterface $order): OrderInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order');
    $storage->resetCache([(string) $order->id()]);
    $this->container->get('entity_type.manager')->getStorage('commerce_order_item')->resetCache();
    $reloaded = $storage->load((string) $order->id());
    assert($reloaded instanceof OrderInterface);
    return $reloaded;
  }

}
