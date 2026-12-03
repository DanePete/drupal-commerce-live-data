<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\Entity\AvailabilityProvider;
use Drupal\commerce_live_data\Entity\Location;
use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\CurrencySwitcher;
use Drupal\commerce_order\AvailabilityResult;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Http\ClientFactory;
use Drupal\key\Entity\Key;
use Drupal\Tests\commerce_live_data\StaticHostResolver;
use Drupal\user\UserInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the money rules at their edges, through real carts and orders.
 *
 * Each case is an ERP answer that is well formed HTTP but not a usable price
 * or stock figure, or a cart that outlived its prices. None of them may be
 * charged or enforced silently.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class MoneyEdgesTest extends LiveDataKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['dblog'];

  /**
   * The mocked ERP.
   */
  protected MockHandler $mock;

  /**
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('remote_data_cache.host_resolver', StaticHostResolver::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    StaticHostResolver::$hosts = ['erp.example.test' => ['11.22.33.44']];
    $this->mock = new MockHandler();
    $this->container->set('http_client_factory', new ClientFactory(HandlerStack::create($this->mock)));
    Key::create([
      'id' => 'erp_token',
      'label' => 'ERP token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'token-abc'],
      'key_input' => 'text_field',
    ])->save();
    $this->customer = $this->createCustomer('olga');
    $this->container->get('current_user')->setAccount($this->customer);
  }

  /**
   * Answers that carry no usable price.
   *
   * @return array<string, array{0: string}>
   *   JSON bodies, keyed by case.
   */
  public static function unusablePriceProvider(): array {
    return [
      'empty items' => ['{"items": []}'],
      'renamed amount' => ['{"items": [{"id": "ID", "price": "52.00", "currency": "USD"}]}'],
      'null amount' => ['{"items": [{"id": "ID", "amount": null, "currency": "USD"}]}'],
    ];
  }

  /**
   * H1: a 200 answer without a usable price is a provider failure.
   *
   * It counts against the breaker, is logged, takes the fallback policy
   * explicitly, and the placed order is flagged.
   */
  #[DataProvider('unusablePriceProvider')]
  public function testUnusablePriceFails(string $body): void {
    $variation = $this->createVariation('ME-1', '60.00');
    $provider = $this->httpPriceProvider();
    $this->mock->append($this->json(str_replace('ID', (string) $variation->id(), $body)));

    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $item = $this->reloadOrder($cart)->getItems()[0];
    $this->assertEquals(new Price('60.00', 'USD'), $item->getUnitPrice(), 'The fallback policy (catalog price) applied.');
    $this->assertSame('fallback', $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $this->assertGreaterThanOrEqual(1, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['failures'], 'The breaker counted it.');
    $this->assertLogged('failed (Invalid response) while pricing a cart or order');

    $order = $this->place($cart);
    $this->assertSame(1, $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_sources']['fallback']);
    $this->assertLogged('was placed while live prices were unavailable');
  }

  /**
   * H1: "no price for this item" is logged and flagged, and shown on the order.
   */
  public function testNotFoundIsFlagged(): void {
    $variation = $this->createVariation('ME-2', '60.00');
    $this->httpPriceProvider();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": false}]}'));
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $this->assertSame('not_found', $this->reloadOrder($cart)->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $this->assertLogged('has no price for');

    $order = $this->place($cart);
    $this->assertSame(1, $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_sources']['not_found']);
    $this->assertLogged('catalog prices for items the live provider has no price for');
    $build = $this->container->get('entity_type.manager')->getViewBuilder('commerce_order')->view($order);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('not priced live', $html, 'The order view says so.');
  }

  /**
   * H2: a zero price is not charged unless the provider allows it.
   */
  public function testZeroPriceIsRejectedByDefault(): void {
    $variation = $this->createVariation('ME-3', '60.00');
    $provider = $this->httpPriceProvider();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "amount": "0", "currency": "USD"}]}'));
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '3');
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('60.00', 'USD'), $order->getItems()[0]->getUnitPrice());
    $this->assertNotSame('0', $order->getTotalPrice()?->getNumber());
    $this->assertLogged('returned a zero price');

    // Genuinely free items: allowed per provider, and still logged.
    $provider->setAllowZeroPrice(TRUE)->save();
    $this->newRequest();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "amount": "0", "currency": "USD"}]}'));
    $lookup = $this->container->get('commerce_live_data.price_manager')->lookup($variation, '3', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertEquals(new Price('0', 'USD'), $lookup->price);
    $this->assertLogged('charged a zero price');
  }

  /**
   * H2: a positive price that rounds to zero is a zero price.
   *
   * 0.004 USD is 0.00 once rounded to the currency. With zero prices not
   * allowed, the line must keep the catalog price, not be given away.
   */
  public function testPriceRoundingToZeroIsRejected(): void {
    $variation = $this->createVariation('ME-3B', '60.00');
    $this->httpPriceProvider();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "amount": "0.004", "currency": "USD"}]}'));
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '3');
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('60.00', 'USD'), $order->getItems()[0]->getUnitPrice());
    $this->assertSame('not_found', $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $this->assertLogged('rounds to zero');
  }

  /**
   * H2: a price too large for an order item is never charged.
   *
   * Commerce stores prices with 13 digits before the decimal point. A larger
   * answer (a sentinel, an amount in the wrong unit) would fail the cart's
   * save on MySQL and PostgreSQL, and be charged as is on SQLite.
   */
  public function testOversizedPriceIsRejected(): void {
    $variation = $this->createVariation('ME-3C', '60.00');
    $this->httpPriceProvider();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "amount": "12345678901234", "currency": "USD"}]}'));
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $this->assertEquals(new Price('60.00', 'USD'), $order->getItems()[0]->getUnitPrice());
    $this->assertSame('fallback', $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);
    $this->assertLogged('too large to charge');
  }

  /**
   * H2: a negative price is never charged.
   */
  public function testNegativePriceIsRejected(): void {
    $variation = $this->createVariation('ME-4', '60.00');
    $provider = $this->httpPriceProvider();
    $provider->setAllowZeroPrice(TRUE)->save();
    $this->mock->append($this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "amount": "-5", "currency": "USD"}]}'));
    $lookup = $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertNull($lookup->price);
    $this->assertSame(LookupStatus::Failed, $lookup->status);
  }

  /**
   * H3: an availability answer without locations never empties a cart.
   */
  public function testMissingLocationsFail(): void {
    $variation = $this->createVariation('ME-5', '60.00');
    $this->createPriceProvider([['ME-5', '50.00']]);
    $provider = $this->httpAvailabilityProvider();
    $answer = $this->json('{"items": [{"id": "' . $variation->id() . '", "found": true, "stock": [{"code": "N1", "available": "5"}]}]}');
    $this->mock->append($answer, clone $answer, clone $answer);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $this->assertCount(1, $this->reloadOrder($cart)->getItems(), 'The line is kept.');
    $this->assertGreaterThanOrEqual(1, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['failures']);
  }

  /**
   * H3: location codes the site does not know mean "unknown", never "zero".
   */
  public function testUnknownLocationCodesAreUnknown(): void {
    Location::create(['id' => 'north', 'label' => 'North DC', 'code' => 'N1'])->save();
    $variation = $this->createVariation('ME-6', '60.00');
    $this->createPriceProvider([['ME-6', '50.00']]);
    $provider = $this->httpAvailabilityProvider();
    $answer = '{"items": [{"id": "' . $variation->id() . '", "found": true, "locations": [{"code": "north", "available": "25"}]}]}';
    $this->mock->append($this->json($answer), $this->json($answer), $this->json($answer));
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '2');
    $this->assertCount(1, $this->reloadOrder($cart)->getItems(), 'The line is kept.');
    $this->assertLogged('reported location codes that match no location');
    $mismatch = \Drupal::keyValue('commerce_live_data.location_mismatch')->get((string) $provider->id());
    $this->assertSame(['north'], $mismatch['codes'] ?? NULL, 'The status page can show the mismatch.');
  }

  /**
   * H4: an order locked at payment is re-validated at placement.
   *
   * The reviewer's case: 80.00 in the cart, the order locked on the payment
   * step, the ERP moves to 95.00, an hour passes, the order is placed.
   */
  public function testPlacementRevalidatesOldPrices(): void {
    $variation = $this->createVariation('ME-7', '100.00');
    $this->createPriceProvider([['ME-7', '80.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();

    \Drupal::state()->set('commerce_live_data_test.price_override', ['ME-7' => '95.00']);
    $this->advanceTime(3600);
    $this->newRequest();
    CallRecorder::reset();
    $order = $this->place($cart);
    $this->assertCount(1, CallRecorder::calls('price'), 'The old price was checked with the provider.');
    $validation = $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_validation'];
    $this->assertSame(1, $validation['changed']);
    $item = $order->getItems()[0];
    $this->assertSame('95', Calculator::trim((string) $item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['provider_amount_at_placement']));
    $this->assertSame('80', Calculator::trim((string) $item->getUnitPrice()?->getNumber()), 'What was paid is not changed after the fact.');
    $this->assertLogged('changed since it was added');
  }

  /**
   * H4: a price that cannot be validated at placement is flagged.
   */
  public function testPlacementFlagsUncheckedPrices(): void {
    $variation = $this->createVariation('ME-8', '100.00');
    $this->createPriceProvider([['ME-8', '80.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();

    \Drupal::state()->set('commerce_live_data_test.price_failure', TRUE);
    $this->advanceTime(3600);
    $this->newRequest();
    $order = $this->place($cart);
    $this->assertSame(1, $order->getData(OrderPlacementSubscriber::ORDER_DATA_KEY)['price_validation']['unchecked']);
    $this->assertLogged('could not be validated');
  }

  /**
   * H4: within the freshness window nothing is checked again.
   */
  public function testPlacementWithinWindowIsNotRechecked(): void {
    $variation = $this->createVariation('ME-9', '100.00');
    $this->createPriceProvider([['ME-9', '70.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    // Locked for payment, so loading it does not refresh it: any call would
    // be the placement check's.
    $order = $this->reloadOrder($cart);
    $order->lock();
    $order->save();
    $this->advanceTime(60);
    $this->newRequest();
    CallRecorder::reset();
    $placed = $this->place($cart);
    $this->assertSame([], CallRecorder::calls('price'));
    $this->assertArrayNotHasKey('price_validation', $placed->getData(OrderPlacementSubscriber::ORDER_DATA_KEY) ?? []);
  }

  /**
   * H5: a line that cannot be priced in the cart's currency never mixes in.
   */
  public function testCartNeverMixesCurrencies(): void {
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    \Drupal::state()->set(CurrencySwitcher::KEY, [(string) $this->customer->id() => 'EUR']);
    \Drupal::state()->set('commerce_live_data_test.answer_in_request_currency', TRUE);
    $first = $this->createVariation('ME-10', '20.00');
    $second = $this->createVariation('ME-11', '20.00');
    $third = $this->createVariation('ME-12', '20.00');
    $this->createPriceProvider([['ME-10', '9.00'], ['ME-11', '8.00'], ['ME-12', '7.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->assertNull($this->addLikeTheForm($cart, $first));
    $this->assertNull($this->addLikeTheForm($this->reloadOrder($cart), $second));
    $this->assertSame('EUR', $this->reloadOrder($cart)->getTotalPrice()?->getCurrencyCode());

    // The ERP now answers the second line in dollars: rejected, and the line
    // keeps its euro price instead of falling back to the dollar catalog.
    \Drupal::state()->set('commerce_live_data_test.currency_override', ['ME-11' => 'USD', 'ME-12' => 'USD']);
    $this->advanceTime(600);
    $this->newRequest();
    $order = $this->reloadOrder($cart);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
    $order = $this->reloadOrder($cart);
    foreach ($order->getItems() as $item) {
      $this->assertSame('EUR', $item->getUnitPrice()?->getCurrencyCode());
    }
    $this->assertSame('held', $order->getItems()[1]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY)['source']);

    // A new line that cannot be priced in euros at all is refused, with a
    // message, before Commerce would add it to the cart and fail.
    $this->newRequest();
    $refused = $this->addLikeTheForm($order, $third);
    $this->assertNotNull($refused);
    $this->assertSame('commerce_live_data_currency', $refused->getCode());
    $this->assertStringContainsString('cannot be priced in EUR', (string) $refused->getReason());
    $order = $this->reloadOrder($cart);
    $this->assertCount(2, $order->getItems());
    $this->assertSame('EUR', $order->getTotalPrice()?->getCurrencyCode());
  }

  /**
   * The surviving mutant: prices pinned by a refresh are released after it.
   */
  public function testPinsAreReleasedAfterRefresh(): void {
    $variation = $this->createVariation('ME-13', '100.00');
    $this->createPriceProvider([['ME-13', '80.00']]);
    $cart = $this->cartProvider->createCart('default', $this->store, $this->customer);
    $this->cartManager->addEntity($cart, $variation, '1');
    \Drupal::state()->set('commerce_live_data_test.price_override', ['ME-13' => '81.00']);
    // Past the reuse window (10 s), well within the pin cap (300 s), in the
    // same process: a released pin is not reused.
    $this->advanceTime(20);
    $lookup = $this->container->get('commerce_live_data.price_manager')->lookup($variation, '1', $this->customer, $this->store, LookupPurpose::Transaction);
    $this->assertSame(LookupSource::Provider, $lookup->source);
    $this->assertEquals(new Price('81.00', 'USD'), $lookup->price);
  }

  /**
   * Adds a variation to the cart the way the add to cart form does.
   *
   * The form prices the new item and checks its availability before handing
   * it to the cart manager; CartManager::addEntity() does neither.
   *
   * @return \Drupal\commerce_order\AvailabilityResult|null
   *   The refusal, or NULL when the item was added.
   */
  protected function addLikeTheForm(OrderInterface $cart, ProductVariationInterface $variation): ?AvailabilityResult {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order_item');
    assert($storage instanceof OrderItemStorageInterface);
    $order_item = $storage->createFromPurchasableEntity($variation, ['quantity' => '1']);
    $context = new Context($this->customer, $this->store);
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', $context);
    $this->assertNotNull($price);
    $order_item->setUnitPrice($price);
    $result = $this->container->get('commerce_order.availability_manager')->check($order_item, $context);
    if ($result->isUnavailable()) {
      return $result;
    }
    $this->cartManager->addOrderItem($cart, $order_item);
    return NULL;
  }

  /**
   * Places an order and returns it reloaded.
   */
  protected function place(OrderInterface $order): OrderInterface {
    $order = $this->reloadOrder($order);
    $order->getState()->applyTransitionById('place');
    $order->save();
    return $this->reloadOrder($order);
  }

  /**
   * Creates the HTTP JSON price provider.
   */
  protected function httpPriceProvider(): PriceProvider {
    $provider = PriceProvider::create([
      'id' => 'erp_http_prices',
      'label' => 'ERP over HTTP',
      'plugin' => 'http_json',
      'configuration' => $this->httpConfiguration('prices'),
      'stale' => ['while_revalidate' => 0, 'if_error' => 0],
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Creates the HTTP JSON availability provider, enforcing stock.
   */
  protected function httpAvailabilityProvider(): AvailabilityProvider {
    $provider = AvailabilityProvider::create([
      'id' => 'erp_http_stock',
      'label' => 'ERP stock over HTTP',
      'plugin' => 'http_json',
      'configuration' => $this->httpConfiguration('stock'),
      'enforce' => TRUE,
    ]);
    $provider->save();
    return $provider;
  }

  /**
   * Returns an HTTP provider configuration.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  protected function httpConfiguration(string $path): array {
    return [
      'endpoint' => 'https://erp.example.test/' . $path,
      'auth_type' => 'bearer',
      'auth_key' => 'erp_token',
      'auth_header' => 'X-Api-Key',
      'connect_timeout' => 1.0,
      'timeout' => 2.5,
      'max_response_bytes' => 1048576,
      'batch_size' => 50,
      'allow_private_network' => FALSE,
      'allow_http' => FALSE,
    ];
  }

  /**
   * Builds a JSON response.
   */
  protected function json(string $body): Response {
    return new Response(200, ['Content-Type' => 'application/json'], $body);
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
    $this->fail(sprintf('No log entry contains "%s". Logged: %s', $text, implode(' | ', $rendered)));
  }

}
