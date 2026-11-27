<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Availability\LiveAvailabilityChecker;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests refusing quantities above the live available quantity.
 */
#[CoversClass(LiveAvailabilityChecker::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class AvailabilityEnforcementTest extends LiveDataKernelTestBase {

  /**
   * Tests enforcement against known quantities.
   */
  public function testEnforcement(): void {
    $customer = $this->createCustomer('dina');
    $variation = $this->createVariation('EN-1', '10.00');
    $provider = $this->createAvailabilityProvider([['EN-1', 'N1', '3'], ['EN-1', 'S1', '2']], ['enforce' => TRUE]);
    $manager = $this->container->get('commerce_order.availability_manager');
    $context = new Context($customer, $this->store);

    $this->assertTrue($manager->check($this->orderItem($variation, '5'), $context)->isNeutral());
    $result = $manager->check($this->orderItem($variation, '6'), $context);
    $this->assertTrue($result->isUnavailable());
    $this->assertStringContainsString('Only 5 of', (string) $result->getReason());
    $this->assertSame('commerce_live_data_insufficient', $result->getCode());

    // Only the configured locations count.
    Location::create(['id' => 'north', 'label' => 'North', 'code' => 'N1'])->save();
    $this->newRequest();
    $this->assertTrue($manager->check($this->orderItem($variation, '4'), $context)->isUnavailable());
    $this->assertTrue($manager->check($this->orderItem($variation, '3'), $context)->isNeutral());

    // Not enforced: never blocks.
    $provider->setEnforcesAvailability(FALSE)->save();
    $this->newRequest();
    $this->assertTrue($manager->check($this->orderItem($variation, '1000'), $context)->isNeutral());
  }

  /**
   * Tests that a stale answer is shown but never enforced.
   *
   * With stale windows on, a "none left" past its lifetime may still be
   * displayed while it is refreshed, but enforcement never reads it: it asks
   * the provider, which may have restocked.
   */
  public function testStaleAnswersNeverBlock(): void {
    $customer = $this->createCustomer('fay');
    $variation = $this->createVariation('EN-5', '10.00');
    $this->createAvailabilityProvider([['EN-5', 'N1', '0']], [
      'enforce' => TRUE,
      'ttl' => ['positive' => 60, 'negative' => 60],
      'stale' => ['while_revalidate' => 300, 'if_error' => 300],
    ]);
    $manager = $this->container->get('commerce_order.availability_manager');
    $context = new Context($customer, $this->store);
    $this->assertTrue($manager->check($this->orderItem($variation, '1'), $context)->isUnavailable(), 'A fresh "none left" blocks.');

    // The provider fails: displays may show the stale "none left", but it
    // does not block.
    \Drupal::state()->set('commerce_live_data_test.stock_failure', TRUE);
    $this->advanceTime(61);
    $this->newRequest();
    $lookup = $this->container->get('commerce_live_data.availability_manager')->lookup($variation, $customer, $this->store);
    $this->assertTrue($lookup->source->isStale());
    $this->assertTrue($manager->check($this->orderItem($variation, '1'), $context)->isNeutral());

    // The provider is back and has restocked: enforcement sees it at once.
    \Drupal::state()->set('commerce_live_data_test.stock_failure', FALSE);
    \Drupal::state()->set('commerce_live_data_test.stock_override', ['EN-5' => ['N1' => '4']]);
    $this->newRequest();
    $this->assertTrue($manager->check($this->orderItem($variation, '4'), $context)->isNeutral());
    $this->assertTrue($manager->check($this->orderItem($variation, '5'), $context)->isUnavailable());
  }

  /**
   * Tests that enforcement asks the provider rather than the display cache.
   *
   * The reviewer's case: a product view caches "5 available" for 60 s, the
   * ERP drops to 0, and 50 s later five units go into the cart.
   */
  public function testEnforcementAsksTheProvider(): void {
    $customer = $this->createCustomer('gus');
    $variation = $this->createVariation('EN-6', '10.00');
    $this->createAvailabilityProvider([['EN-6', 'N1', '5']], [
      'enforce' => TRUE,
      'ttl' => ['positive' => 60, 'negative' => 300],
    ]);
    $this->assertTrue($this->container->get('commerce_live_data.availability_manager')->lookup($variation, $customer, $this->store)->response?->isInStock());

    \Drupal::state()->set('commerce_live_data_test.stock_override', ['EN-6' => ['N1' => '0']]);
    $this->advanceTime(50);
    $this->newRequest();
    CallRecorder::reset();
    $this->assertTrue($this->container->get('commerce_live_data.availability_manager')->lookup($variation, $customer, $this->store)->response?->isInStock(), 'The product page still shows the cached figure.');
    $cart = $this->cartProvider->createCart('default', $this->store, $customer);
    $this->cartManager->addEntity($cart, $variation, '5');
    $cart = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((string) $cart->id());
    $this->assertInstanceOf(OrderInterface::class, $cart);
    $this->assertCount(0, $cart->getItems(), 'The cart refresh asked the provider and removed the line.');
    $this->assertNotEmpty(CallRecorder::calls('availability'));
  }

  /**
   * M2: the check made before an item joins a cart asks the provider.
   *
   * The add to cart form and custom code call the availability manager with
   * no order refresh in front of it, so nothing else seeds a fresh answer: a
   * cached "5 in stock" must not let the item in after the ERP dropped to 0.
   */
  public function testAddToCartCheckAsksTheProvider(): void {
    $customer = $this->createCustomer('hugo');
    $variation = $this->createVariation('EN-7', '10.00');
    $this->createAvailabilityProvider([['EN-7', 'N1', '5']], [
      'enforce' => TRUE,
      'ttl' => ['positive' => 60, 'negative' => 300],
    ]);
    $this->assertTrue($this->container->get('commerce_live_data.availability_manager')->lookup($variation, $customer, $this->store)->response?->isInStock());

    \Drupal::state()->set('commerce_live_data_test.stock_override', ['EN-7' => ['N1' => '0']]);
    $this->advanceTime(50);
    $this->newRequest();
    CallRecorder::reset();
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order_item');
    $this->assertInstanceOf(OrderItemStorageInterface::class, $storage);
    $order_item = $storage->createFromPurchasableEntity($variation, ['quantity' => '1']);
    $result = $this->container->get('commerce_order.availability_manager')->check($order_item, new Context($customer, $this->store));
    $this->assertTrue($result->isUnavailable(), 'The cached figure did not let the item in.');
    $this->assertNotEmpty(CallRecorder::calls('availability'), 'The provider was asked.');
  }

  /**
   * Tests that out of stock blocks, backorderable and unknown items do not.
   */
  public function testOutOfStockBackorderAndUnknown(): void {
    $customer = $this->createCustomer('eli');
    $sold_out = $this->createVariation('EN-2', '10.00');
    $backorder = $this->createVariation('EN-3', '10.00');
    $unknown = $this->createVariation('EN-4', '10.00');
    $this->createAvailabilityProvider([['EN-2', 'N1', '0'], ['EN-3', 'N1', '0']], ['enforce' => TRUE], ['EN-3']);
    $manager = $this->container->get('commerce_order.availability_manager');
    $context = new Context($customer, $this->store);

    $result = $manager->check($this->orderItem($sold_out, '1'), $context);
    $this->assertTrue($result->isUnavailable());
    $this->assertStringContainsString('is out of stock', (string) $result->getReason());
    $this->assertTrue($manager->check($this->orderItem($backorder, '9'), $context)->isNeutral());
    $this->assertTrue($manager->check($this->orderItem($unknown, '9'), $context)->isNeutral());
  }

  /**
   * Tests that an outage never blocks a purchase or empties a cart.
   */
  public function testOutageNeverBlocks(): void {
    $customer = $this->createCustomer('fay');
    $variation = $this->createVariation('EN-5', '10.00');
    $this->createAvailabilityProvider([['EN-5', 'N1', '0']], ['enforce' => TRUE]);
    \Drupal::state()->set('commerce_live_data_test.stock_failure', TRUE);
    $manager = $this->container->get('commerce_order.availability_manager');
    $this->assertTrue($manager->check($this->orderItem($variation, '1'), new Context($customer, $this->store))->isNeutral());

    // A cart refresh during the outage keeps the item.
    $cart = $this->cartProvider->createCart('default', $this->store, $customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $this->newRequest();
    $cart = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((string) $cart->id());
    $this->assertInstanceOf(OrderInterface::class, $cart);
    $this->assertCount(1, $cart->getItems());
  }

  /**
   * Builds an unsaved order item.
   */
  protected function orderItem(ProductVariationInterface $variation, string $quantity): OrderItemInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order_item');
    assert($storage instanceof OrderItemStorageInterface);
    $item = $storage->createFromPurchasableEntity($variation, ['quantity' => $quantity]);
    assert($item instanceof OrderItemInterface);
    return $item;
  }

}
