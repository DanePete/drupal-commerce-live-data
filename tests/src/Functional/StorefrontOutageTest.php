<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Entity\PriceProvider;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\remote_data_cache\CircuitState;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a provider outage never takes the storefront down.
 *
 * With the ERP failing in every way the module can see (error responses,
 * an open circuit, a plugin bug, an endpoint that refuses connections), the
 * product page, the fragments, add to cart and the cart all keep working on
 * catalog prices, and the cart records why.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class StorefrontOutageTest extends LiveDataBrowserTestBase {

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
    $this->product = $this->createLiveProduct('Widget', ['OUT-1' => '40.00']);
  }

  /**
   * Tests a failing ERP: error answers, then an open circuit.
   */
  public function testFailingProvider(): void {
    $provider = $this->createFakePriceProvider(
      [['OUT-1', '31.00']],
      ['circuit' => ['threshold' => 2, 'cooldown' => 300]],
    );
    $this->createFakeAvailabilityProvider([['OUT-1', 'N1', '5']]);
    $state = $this->container->get('state');
    $state->set('commerce_live_data_test.price_failure', TRUE);
    $state->set('commerce_live_data_test.stock_failure', TRUE);
    $this->drupalLogin($this->customer);

    $this->assertStorefrontWorks();
    // The failures opened the circuit; the storefront still works, and the
    // provider is no longer called.
    $this->assertSame(CircuitState::Open, $this->container->get('remote_data_cache.circuit_breaker')->getRecord($provider)['state']);
    $calls = count($this->providerCalls('price'));
    $this->drupalGet($this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$40.00');
    $this->assertCount($calls, $this->providerCalls('price'), 'An open circuit skips the provider.');
  }

  /**
   * Tests a provider plugin with a bug.
   */
  public function testBrokenPlugin(): void {
    PriceProvider::create([
      'id' => 'broken',
      'label' => 'Broken',
      'plugin' => 'test_broken',
      'configuration' => [],
    ])->save();
    $this->drupalLogin($this->customer);
    $this->assertStorefrontWorks();
  }

  /**
   * Tests an HTTP provider whose endpoint refuses connections.
   */
  public function testUnreachableEndpoint(): void {
    // A loopback port nothing listens on: connections are refused at once.
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->assertIsResource($socket);
    $name = (string) stream_socket_get_name($socket, FALSE);
    fclose($socket);
    PriceProvider::create([
      'id' => 'erp_http',
      'label' => 'ERP over HTTP',
      'plugin' => 'http_json',
      'configuration' => [
        'endpoint' => 'http://' . $name . '/prices',
        'auth_type' => 'none',
        'auth_key' => '',
        'auth_header' => 'X-Api-Key',
        'connect_timeout' => 0.5,
        'timeout' => 1.0,
        'max_response_bytes' => 1048576,
        'batch_size' => 50,
        'allow_private_network' => TRUE,
        'allow_http' => TRUE,
      ],
    ])->save();
    $this->drupalLogin($this->customer);
    $this->assertStorefrontWorks();
  }

  /**
   * Walks the storefront and asserts that it works on catalog prices.
   */
  protected function assertStorefrontWorks(): void {
    $variation = $this->firstVariation($this->product);
    $this->drupalGet($this->product->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Widget');
    $this->assertSession()->elementExists('css', '[data-commerce-live-data-slot="' . $this->priceToken($variation) . '"]');

    $this->drupalGet($this->fragmentUrl([$this->priceToken($variation), $this->availabilityToken($variation)]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$40.00');

    // Add to cart through the real form.
    $this->drupalGet($this->product->toUrl());
    $this->submitForm([], 'Add to cart');
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet('/cart');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('$40.00');

    $orders = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadByProperties(['uid' => $this->customer->id()]);
    $order = reset($orders);
    $this->assertInstanceOf(OrderInterface::class, $order);
    $this->assertInstanceOf(Order::class, $order);
    $record = $order->getItems()[0]->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
    $this->assertIsArray($record);
    $this->assertSame('fallback', $record['source']);
  }

}
