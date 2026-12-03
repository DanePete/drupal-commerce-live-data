<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Availability\LiveAvailabilityChecker;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\LocationsEvent;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_price\Calculator;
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
   * Tests enforcement with numeric location codes (warehouse numbers).
   *
   * A customer asking for what the configured locations hold must not be
   * told the item is out of stock (and have it removed from the cart)
   * because the codes are numbers.
   */
  public function testNumericLocationCodes(): void {
    $customer = $this->createCustomer('ivo');
    $variation = $this->createVariation('EN-8', '10.00');
    Location::create(['id' => 'warehouse_10', 'label' => 'Warehouse 10', 'code' => '10'])->save();
    Location::create(['id' => 'warehouse_20', 'label' => 'Warehouse 20', 'code' => '20'])->save();
    $this->createAvailabilityProvider([['EN-8', '10', '3'], ['EN-8', '20', '2'], ['EN-8', '30', '50']], ['enforce' => TRUE]);
    $manager = $this->container->get('commerce_order.availability_manager');
    $context = new Context($customer, $this->store);

    $this->assertTrue($manager->check($this->orderItem($variation, '5'), $context)->isNeutral(), 'Five are held at the configured warehouses.');
    $result = $manager->check($this->orderItem($variation, '6'), $context);
    $this->assertTrue($result->isUnavailable());
    $this->assertStringContainsString('Only 5 of', (string) $result->getReason());
  }

  /**
   * Tests that two lines of the same item cannot oversell together.
   *
   * Lines are not combined when the add to cart form says so, or when they
   * differ in another field: ten in stock must not sell as six plus six.
   */
  public function testSeparateLinesOfOneItemShareTheStock(): void {
    $customer = $this->createCustomer('jon');
    $variation = $this->createVariation('EN-9', '10.00');
    $this->createAvailabilityProvider([['EN-9', 'N1', '10']], ['enforce' => TRUE]);
    $cart = $this->cartProvider->createCart('default', $this->store, $customer);
    $this->cartManager->addEntity($cart, $variation, '6', FALSE);
    $this->newRequest();
    $this->cartManager->addEntity($cart, $variation, '6', FALSE);
    $this->newRequest();
    $cart = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((string) $cart->id());
    $this->assertInstanceOf(OrderInterface::class, $cart);
    $total = '0';
    foreach ($cart->getItems() as $item) {
      $total = Calculator::add($total, (string) $item->getQuantity());
    }
    $this->assertLessThanOrEqual(10, (int) $total, 'The cart holds no more than the provider has.');
    $this->assertCount(1, $cart->getItems(), 'The first line keeps its quantity.');

    // Within the stock, separate lines are fine.
    $this->newRequest();
    $order_item = $cart->getItems()[0];
    $this->cartManager->addEntity($cart, $variation, '4', FALSE);
    $cart = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((string) $cart->id());
    $this->assertInstanceOf(OrderInterface::class, $cart);
    $this->assertCount(2, $cart->getItems());
    $this->assertSame((string) $order_item->id(), (string) $cart->getItems()[0]->id());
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
   * Tests stock when a LOCATIONS subscriber narrows a customer's locations.
   *
   * A customer may buy only from their own branch. An answer that lists other
   * branches but not theirs means none for them: not "unknown" (which never
   * blocks), and not a code mismatch for the status page, since every code
   * in it is a known location. A filter that leaves the customer no location
   * must not widen to every code the provider sent.
   */
  public function testCustomerLocationFilter(): void {
    $customer = $this->createCustomer('kai');
    $variation = $this->createVariation('EN-10', '10.00');
    Location::create(['id' => 'north', 'label' => 'North', 'code' => 'N1'])->save();
    Location::create(['id' => 'south', 'label' => 'South', 'code' => 'S1'])->save();
    Location::create(['id' => 'branch', 'label' => 'Branch', 'code' => 'B1'])->save();
    $this->createAvailabilityProvider([['EN-10', 'N1', '12'], ['EN-10', 'S1', '3']], ['enforce' => TRUE]);
    $allowed = ['B1'];
    $this->container->get('event_dispatcher')->addListener(LiveDataEvents::LOCATIONS, static function (LocationsEvent $event) use (&$allowed): void {
      $event->setLocations(array_filter($event->getLocations(), static fn ($location): bool => in_array($location->code, $allowed, TRUE)));
    });
    $manager = $this->container->get('commerce_order.availability_manager');
    $context = new Context($customer, $this->store);
    $fragments = $this->container->get('commerce_live_data.fragment_builder');

    $this->assertTrue($manager->check($this->orderItem($variation, '1'), $context)->isUnavailable(), 'The branch has none.');
    $this->assertSame('out_of_stock', $fragments->data($variation, $customer, $this->store)[0]['availability']['status']);
    $this->assertSame([], \Drupal::keyValue(LocationRepository::MISMATCH_COLLECTION)->getAll(), 'Known codes are no mismatch.');

    // The customer's own branch counts, the others do not.
    $allowed = ['S1'];
    $this->newRequest();
    $this->assertTrue($manager->check($this->orderItem($variation, '3'), $context)->isNeutral());
    $this->assertTrue($manager->check($this->orderItem($variation, '4'), $context)->isUnavailable());

    // No location left for the customer: nothing is counted or shown.
    $allowed = [];
    $this->newRequest();
    $this->assertTrue($manager->check($this->orderItem($variation, '1'), $context)->isUnavailable());
    $data = $fragments->data($variation, $customer, $this->store)[0]['availability'];
    $this->assertSame('out_of_stock', $data['status']);
    $this->assertSame([], $data['locations'], 'No other branch is shown.');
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
