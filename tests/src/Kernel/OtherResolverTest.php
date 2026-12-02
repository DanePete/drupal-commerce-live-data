<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\Render\FragmentBuilder;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_live_data_test\EventSubscriber\CurrencySwitcher;
use Drupal\commerce_live_data_test\Resolver\PriceListResolver;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Calculator;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests fragments when another price resolver runs before this module's.
 *
 * A price list module ahead of the live resolver may price per user, and
 * on Commerce 3 it cannot say so. A shared ("does not vary by customer")
 * provider must then not let one user's price list price reach another.
 */
#[CoversClass(FragmentBuilder::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class OtherResolverTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('commerce_live_data_test.price_list_resolver', PriceListResolver::class)
      ->addArgument(new Reference('state'))
      ->addTag('commerce_price.price_resolver', ['priority' => 600]);
  }

  /**
   * Tests that the fragment then varies per user.
   */
  public function testFragmentVariesPerUser(): void {
    $listed = $this->createCustomer('jo');
    $other = $this->createCustomer('kai');
    $variation = $this->createVariation('OR-1', '25.00');
    $this->createPriceProvider([['OR-1', '19.50']])->setVariesByCustomer(FALSE)->save();
    \Drupal::state()->set(PriceListResolver::KEY, [(string) $listed->id() => '12.00']);
    $builder = $this->container->get('commerce_live_data.fragment_builder');
    $token = FragmentToken::price((int) $variation->id(), FALSE, 'symbol', FALSE);

    $build = $builder->build($variation, $token, $listed, $this->store);
    $this->assertContains('user', CacheableMetadata::createFromRenderArray($build)->getCacheContexts());
    $this->assertStringContainsString('$12.00', (string) $this->container->get('renderer')->renderInIsolation($build));

    $this->newRequest();
    $build = $builder->build($variation, $token, $other, $this->store);
    $this->assertStringContainsString('$19.50', (string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * Tests that the cart line records the price actually charged.
   *
   * When a resolver ahead of this module's set the price, the line must not
   * claim it was priced live.
   */
  public function testCartLineRecordsTheChargedPrice(): void {
    $listed = $this->createCustomer('lars');
    $variation = $this->createVariation('OR-2', '25.00');
    $this->createPriceProvider([['OR-2', '19.50']]);
    \Drupal::state()->set(PriceListResolver::KEY, [(string) $listed->id() => '12.00']);
    $cart = $this->cartProvider->createCart('default', $this->store, $listed);
    $this->cartManager->addEntity($cart, $variation, '1');
    $this->container->get('entity_type.manager')->getStorage('commerce_order_item')->resetCache();
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((string) $cart->id());
    $this->assertInstanceOf(OrderInterface::class, $order);
    $record = $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertIsArray($record);
    $this->assertSame('overridden', $record['source']);
    $this->assertSame('12', Calculator::trim((string) $record['charged']));
  }

  /**
   * Tests a line priced by another resolver in another currency.
   *
   * The customer is priced live in euros, but a price list ahead of this
   * module's prices the line in dollars. Recording where the price came
   * from must not stop the cart from saving.
   */
  public function testOverriddenInAnotherCurrency(): void {
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $listed = $this->createCustomer('mia');
    \Drupal::state()->set(CurrencySwitcher::KEY, [(string) $listed->id() => 'EUR']);
    \Drupal::state()->set('commerce_live_data_test.answer_in_request_currency', TRUE);
    $variation = $this->createVariation('OR-3', '25.00');
    $this->createPriceProvider([['OR-3', '19.50']]);
    \Drupal::state()->set(PriceListResolver::KEY, [(string) $listed->id() => '12.00']);
    $cart = $this->cartProvider->createCart('default', $this->store, $listed);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $item = $order->getItems()[0];
    $this->assertSame('USD', $item->getUnitPrice()?->getCurrencyCode());
    $record = $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertIsArray($record);
    $this->assertSame('overridden', $record['source']);
  }

  /**
   * Tests that the placement check compares live prices with live prices.
   *
   * A line another resolver priced differs from the live price by design;
   * at placement it is "changed" only when the live price itself moved.
   */
  public function testPlacementCheckOfOverriddenLine(): void {
    $listed = $this->createCustomer('noa');
    $variation = $this->createVariation('OR-4', '25.00');
    $this->createPriceProvider([['OR-4', '19.50']]);
    \Drupal::state()->set(PriceListResolver::KEY, [(string) $listed->id() => '12.00']);
    $cart = $this->cartProvider->createCart('default', $this->store, $listed);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();

    $this->advanceTime(3600);
    $this->newRequest();
    $order = $this->reloadOrder($cart);
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = $this->reloadOrder($cart);
    $validation = $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_validation'] ?? NULL;
    $this->assertSame(['validated' => 1, 'changed' => 0, 'unchecked' => 0], $validation, 'The live price did not change.');
    $this->assertSame('12', Calculator::trim((string) $order->getItems()[0]->getUnitPrice()?->getNumber()));

    // When the live price does move, it is reported.
    $this->cartProvider->clearCaches();
    $cart2 = $this->cartProvider->createCart('default', $this->store, $listed);
    $this->cartManager->addEntity($cart2, $variation, '1');
    $order = $this->reloadOrder($cart2);
    $order->lock();
    $order->save();
    \Drupal::state()->set('commerce_live_data_test.price_override', ['OR-4' => '21.00']);
    $this->advanceTime(3600);
    $this->newRequest();
    $order = $this->reloadOrder($cart2);
    $order->getState()->applyTransitionById('place');
    $order->save();
    $order = $this->reloadOrder($cart2);
    $this->assertSame(1, $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_validation']['changed']);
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
