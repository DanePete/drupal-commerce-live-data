<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\Resolver\LivePriceResolver;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\EventRecorder;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that carts and orders are priced fresh, never from the display cache.
 *
 * The rule: the price used for the cart and the order is the one the
 * provider returned at add-to-cart or recalculation time, never a cached
 * display price. The fake provider's answers are changed through state, the
 * way an ERP's price changes without Drupal being told.
 *
 * @see \Drupal\commerce_live_data\LivePriceManager
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class TransactionPricingTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['dblog'];

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    $this->customer = $this->createCustomer('nora');
    $this->container->get('current_user')->setAccount($this->customer);
  }

  /**
   * Tests that a stale cached display price is never charged.
   */
  public function testCartUsesFreshPriceNotCachedDisplay(): void {
    $variation = $this->createVariation('NW-100', '100.00');
    $this->createPriceProvider([['NW-100', '80.00']]);

    // A product page shows 80.00 and caches it for five minutes.
    $this->assertEquals(new Price('80.00', 'USD'), $this->displayPrice($variation));
    // The ERP's price changes; Drupal is not told.
    $this->setPriceOverride('NW-100', '83.00');
    $this->newRequest();
    // Displays keep the cached 80.00 within the TTL: the cache is in use.
    $this->assertEquals(new Price('80.00', 'USD'), $this->displayPrice($variation));
    $calls_before_cart = count(CallRecorder::calls('price'));

    // Adding to the cart asks the provider again and gets 83.00.
    $this->newRequest();
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '2');
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('83.00', 'USD'), $order->getItems()[0]->getUnitPrice());
    $this->assertEquals(new Price('166.00', 'USD'), $order->getTotalPrice());
    $this->assertGreaterThan($calls_before_cart, count(CallRecorder::calls('price')));

    // The ERP changes again. A recalculation (any save of the draft order)
    // picks up the new price, again from the provider.
    $this->setPriceOverride('NW-100', '79.00');
    $this->advanceTime(30);
    $this->newRequest();
    $order = $this->reloadOrder($cart);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
    $order = $this->reloadOrder($cart);
    $item = $order->getItems()[0];
    $this->assertEquals(new Price('79.00', 'USD'), $item->getUnitPrice());
    $this->assertEquals(new Price('158.00', 'USD'), $order->getTotalPrice());

    // The order item records where its price came from.
    $record = $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertSame('live', $record['source']);
    $this->assertSame('erp_prices', $record['provider']);
    $this->assertSame('79.00', $record['amount']);
    $this->assertSame('USD', $record['currency']);
    $this->assertSame('2', $record['quantity']);
    $this->assertSame(self::START + 30, $record['fetched']);

    // The fresh answer was written to the display cache for its quantity,
    // so a display of two items shows what the cart charges, without a call.
    $this->newRequest();
    CallRecorder::reset();
    $display_of_two = $this->container->get('commerce_live_data.price_manager')->lookup($variation, '2', $this->customer, $this->store, LookupPurpose::Display);
    $this->assertEquals(new Price('79.00', 'USD'), $display_of_two->price);
    $this->assertSame(LookupSource::Cache, $display_of_two->source);
    $this->assertSame([], CallRecorder::calls('price'));
    // The single-unit display keeps its own cached answer until its TTL.
    $this->assertEquals(new Price('80.00', 'USD'), $this->displayPrice($variation));
    $this->advanceTime(300);
    $this->newRequest();
    $this->assertEquals(new Price('79.00', 'USD'), $this->displayPrice($variation));
  }

  /**
   * Tests that one refresh prices every item with one batched call.
   */
  public function testRefreshIsBatched(): void {
    $skus = ['NW-201', 'NW-202', 'NW-203'];
    $variations = [];
    $rows = [];
    foreach ($skus as $index => $sku) {
      $variations[] = $this->createVariation($sku, '10.00');
      $rows[] = [$sku, (string) (5 + $index) . '.00'];
    }
    $this->createPriceProvider($rows);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    foreach ($variations as $variation) {
      $this->cartManager->addEntity($cart, $variation, '1', TRUE, FALSE);
    }
    $cart->save();
    $this->assertCount(1, CallRecorder::calls('price'), 'Saving the cart priced all three items in one call.');
    $this->advanceTime(60);
    $this->newRequest();
    CallRecorder::reset();

    $order = $this->reloadOrder($cart);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();

    $calls = CallRecorder::calls('price');
    $this->assertCount(1, $calls, 'One provider call for the whole refresh.');
    $this->assertEqualsCanonicalizing($skus, $calls[0]['skus']);
    $this->assertEquals(new Price('18.00', 'USD'), $this->reloadOrder($cart)->getTotalPrice());
  }

  /**
   * Tests the default fallback: catalog price, recorded, logged, announced.
   */
  public function testOutageFallsBackToCatalogPrice(): void {
    $variation = $this->createVariation('NW-300', '60.00');
    $this->createPriceProvider([['NW-300', '50.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $this->assertEquals(new Price('50.00', 'USD'), $this->reloadOrder($cart)->getItems()[0]->getUnitPrice());

    // The ERP goes down.
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(60);
    $this->newRequest();
    $order = $this->reloadOrder($cart);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();

    $item = $this->reloadOrder($cart)->getItems()[0];
    $this->assertEquals(new Price('60.00', 'USD'), $item->getUnitPrice());
    $record = $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertSame('fallback', $record['source']);
    $this->assertSame('http_status', $record['reason']);
    $this->assertArrayNotHasKey('amount', $record);

    $this->assertLogged('priced from the catalog: NW-300');
    $fallbacks = $this->recordedEvents('fallback');
    $this->assertCount(1, $fallbacks);
    $this->assertSame('transaction', $fallbacks[0]['purpose']);
    $this->assertEquals($cart->id(), $fallbacks[0]['order']);
    $this->assertFalse($fallbacks[0]['kept']);
  }

  /**
   * Tests the "keep last" policy and its age limit.
   */
  public function testKeepLastPolicy(): void {
    $variation = $this->createVariation('NW-400', '60.00');
    $provider = $this->createPriceProvider([['NW-400', '52.00']]);
    $provider->setTransactionPolicy(PriceProviderInterface::POLICY_KEEP_LAST, 600, 10)->save();
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');

    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(120);
    $this->refresh($cart);
    $item = $this->reloadOrder($cart)->getItems()[0];
    $this->assertEquals(new Price('52.00', 'USD'), $item->getUnitPrice(), 'The recent live price is kept.');
    $record = $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertSame('kept', $record['source']);
    // The age is measured from the original live answer, not the last keep.
    $this->assertSame(self::START, $record['fetched']);
    $this->assertLogged('kept their last live price: NW-400');

    // Past the age limit the catalog price is used.
    $this->advanceTime(600);
    $this->refresh($cart);
    $item = $this->reloadOrder($cart)->getItems()[0];
    $this->assertEquals(new Price('60.00', 'USD'), $item->getUnitPrice());
    $this->assertSame('fallback', $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
  }

  /**
   * Tests that an order placed with fallback prices is flagged.
   */
  public function testPlacedOrderIsFlagged(): void {
    $live = $this->createVariation('NW-500', '10.00');
    $other = $this->createVariation('NW-501', '20.00');
    $this->createPriceProvider([['NW-500', '9.00'], ['NW-501', '18.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $live, '1');
    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(60);
    $this->newRequest();
    $this->cartManager->addEntity($this->reloadOrder($cart), $other, '1');

    $order = $this->reloadOrder($cart);
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = $this->reloadOrder($cart);
    $this->assertSame([
      'live' => 0,
      'overridden' => 0,
      'kept' => 0,
      'held' => 0,
      'fallback' => 2,
      'not_found' => 0,
    ], $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_sources']);
    $this->assertLogged('was placed while live prices were unavailable');
  }

  /**
   * Tests that the same item is not priced again within the reuse window.
   */
  public function testAddToCartReusesFreshAnswerWithinOneProcess(): void {
    $variation = $this->createVariation('NW-600', '10.00');
    $this->createPriceProvider([['NW-600', '7.00']]);
    $prices = $this->container->get('commerce_live_data.price_manager');
    $first = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $second = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(LookupSource::Provider, $first->source);
    $this->assertSame(LookupSource::Memo, $second->source);
    $this->assertCount(1, CallRecorder::calls('price'));

    // After the window, even the same process asks again.
    $this->advanceTime(11);
    $third = $prices->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(LookupSource::Provider, $third->source);
    $this->assertCount(2, CallRecorder::calls('price'));
  }

  /**
   * Tests that an overridden unit price is never touched.
   */
  public function testOverriddenUnitPriceIsLeftAlone(): void {
    $variation = $this->createVariation('NW-700', '10.00');
    $this->createPriceProvider([['NW-700', '7.00']]);
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order_item');
    assert($storage instanceof OrderItemStorageInterface);
    $order_item = $storage->createFromPurchasableEntity($variation);
    assert($order_item instanceof OrderItemInterface);
    $order_item->setUnitPrice(new Price('3.00', 'USD'), TRUE);
    $order_item->save();
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store,
      'uid' => $this->customer,
      'state' => 'draft',
      'order_items' => [$order_item],
    ]);
    $order->save();
    $this->assertEquals(new Price('3.00', 'USD'), $this->reloadOrder($order)->getItems()[0]->getUnitPrice());
    $this->assertSame([], CallRecorder::calls('price'));
  }

  /**
   * Tests that staff overriding a live-priced line is recorded as such.
   *
   * The line was priced live, then given a unit price by hand. It must not
   * go on counting as "priced live" with the provider's amount as charged.
   */
  public function testManualOverrideOfLivePricedLineIsRecorded(): void {
    $variation = $this->createVariation('NW-701', '10.00');
    $this->createPriceProvider([['NW-701', '7.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $item = $this->reloadOrder($cart)->getItems()[0];
    $this->assertSame('live', $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);

    $item->setUnitPrice(new Price('3.00', 'USD'), TRUE);
    $item->save();
    $this->refresh($cart);
    $order = $this->reloadOrder($cart);
    $record = $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertSame('overridden', $record['source']);
    $this->assertSame('3', Calculator::trim((string) $record['charged']));

    // Placed long after: a price set by hand is not checked with the provider.
    $this->advanceTime(3600);
    $this->newRequest();
    CallRecorder::reset();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $data = $this->reloadOrder($cart)->getData(OrderPlacementSubscriber::ORDER_DATA_KEY);
    $this->assertSame(1, $data['price_sources']['overridden']);
    $this->assertSame(0, $data['price_sources']['live']);
    $this->assertArrayNotHasKey('price_validation', $data);
    $this->assertSame([], CallRecorder::calls('price'));
  }

  /**
   * Returns the price a product page would display.
   */
  protected function displayPrice(ProductVariationInterface $variation): ?Price {
    $context = new Context($this->customer, $this->store, NULL, [
      'field_name' => 'price',
      LivePriceResolver::CONTEXT_PURPOSE => 'display',
    ]);
    return $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', $context);
  }

  /**
   * Changes the fake ERP's price for a SKU without a config save.
   */
  protected function setPriceOverride(string $sku, string $amount): void {
    $state = \Drupal::state();
    $overrides = $state->get('commerce_live_data_test.price_override', []);
    $overrides[$sku] = $amount;
    $state->set('commerce_live_data_test.price_override', $overrides);
  }

  /**
   * Recalculates an order in a fresh request.
   */
  protected function refresh(OrderInterface $order): void {
    $this->newRequest();
    $order = $this->reloadOrder($order);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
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

  /**
   * Asserts that a log message containing the text was written.
   */
  protected function assertLogged(string $text): void {
    $messages = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'commerce_live_data')
      ->execute()
      ?->fetchAll() ?? [];
    $rendered = [];
    foreach ($messages as $message) {
      $variables = unserialize($message->variables, ['allowed_classes' => FALSE]);
      $rendered[] = strip_tags(strtr($message->message, is_array($variables) ? array_map('strval', array_filter($variables, 'is_scalar')) : []));
    }
    foreach ($rendered as $line) {
      if (str_contains($line, $text)) {
        $this->addToAssertionCount(1);
        return;
      }
    }
    $this->fail(sprintf('No log message contains "%s". Messages: %s', $text, implode(' | ', $rendered)));
  }

  /**
   * Returns the recorded events of a type.
   *
   * @return list<array<string, mixed>>
   *   The events.
   */
  protected function recordedEvents(string $type): array {
    \Drupal::state()->resetCache();
    return array_values(array_filter(\Drupal::state()->get(EventRecorder::KEY, []), static fn (array $event): bool => $event['event'] === $type));
  }

}
