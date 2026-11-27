<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_live_data\Resolver\LivePriceResolver;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\CurrencySwitcher;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Core\Session\AnonymousUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the live price resolver in Commerce's resolver chain.
 */
#[CoversClass(LivePriceResolver::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class LivePriceResolverTest extends LiveDataKernelTestBase {

  /**
   * Tests that customers get their own prices, and that the chain wins.
   */
  public function testCustomerPrices(): void {
    $alice = $this->createCustomer('alice');
    $bob = $this->createCustomer('bob');
    $variation = $this->createVariation('ACME-100', '50.00');
    $this->createPriceProvider([
      ['ACME-100', '41.00', (string) $alice->id()],
      ['ACME-100', '45.50'],
    ]);
    $resolver = $this->container->get('commerce_price.chain_price_resolver');

    $this->assertEquals(new Price('41.00', 'USD'), $resolver->resolve($variation, '1', new Context($alice, $this->store)));
    $this->assertEquals(new Price('45.50', 'USD'), $resolver->resolve($variation, '1', new Context($bob, $this->store)));
    // The provider was asked with each customer's own key.
    $customers = array_column(CallRecorder::calls('price'), 'customer');
    $this->assertSame([(string) $alice->id(), (string) $bob->id()], $customers);
  }

  /**
   * Tests that the context's customer is priced, not the current user.
   *
   * An administrator editing a customer's order must see the customer's
   * price; Commerce passes the order's customer in the context.
   */
  public function testContextCustomerNotCurrentUser(): void {
    $admin = $this->createCustomer('admin_editor');
    $customer = $this->createCustomer('carol');
    $this->container->get('current_user')->setAccount($admin);
    $variation = $this->createVariation('ACME-200', '20.00');
    $this->createPriceProvider([
      ['ACME-200', '11.00', (string) $customer->id()],
      ['ACME-200', '19.00', (string) $admin->id()],
    ]);
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context($customer, $this->store));
    $this->assertEquals(new Price('11.00', 'USD'), $price);
  }

  /**
   * Tests the purpose detection rules.
   */
  public function testPurpose(): void {
    $customer = $this->createCustomer('dave');
    $this->assertSame(LookupPurpose::Transaction, LivePriceResolver::purpose(new Context($customer, $this->store)));
    $this->assertSame(LookupPurpose::Display, LivePriceResolver::purpose(new Context($customer, $this->store, NULL, ['field_name' => 'price'])));
    $this->assertSame(LookupPurpose::Display, LivePriceResolver::purpose(new Context($customer, $this->store, NULL, [LivePriceResolver::CONTEXT_PURPOSE => 'display'])));
    $this->assertSame(LookupPurpose::Transaction, LivePriceResolver::purpose(new Context($customer, $this->store, NULL, [
      'field_name' => 'price',
      LivePriceResolver::CONTEXT_PURPOSE => 'transaction',
    ])));
  }

  /**
   * Tests that other price fields, such as the list price, are left alone.
   */
  public function testOtherPriceFieldsAreNotLive(): void {
    $customer = $this->createCustomer('erin');
    $variation = $this->createVariation('ACME-300', '30.00');
    $variation->set('list_price', new Price('35.00', 'USD'))->save();
    $this->createPriceProvider([['ACME-300', '25.00']]);
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context($customer, $this->store, NULL, ['field_name' => 'list_price']));
    $this->assertEquals(new Price('35.00', 'USD'), $price);
    $this->assertSame([], CallRecorder::calls('price'));
  }

  /**
   * Tests variation type scoping and disabled providers.
   */
  public function testScope(): void {
    ProductVariationType::create([
      'id' => 'service',
      'label' => 'Service',
      'orderItemType' => 'default',
    ])->save();
    $customer = $this->createCustomer('frank');
    $goods = $this->createVariation('ACME-400', '40.00');
    $service = $this->createVariation('SVC-1', '90.00', 'service');
    $provider = $this->createPriceProvider([['ACME-400', '33.00'], ['SVC-1', '70.00']], ['variation_types' => ['default']]);
    $resolver = $this->container->get('commerce_price.chain_price_resolver');

    $this->assertEquals(new Price('33.00', 'USD'), $resolver->resolve($goods, '1', new Context($customer, $this->store)));
    $this->assertEquals(new Price('90.00', 'USD'), $resolver->resolve($service, '1', new Context($customer, $this->store)));

    $provider->setStatus(FALSE)->save();
    $this->newRequest();
    $this->assertEquals(new Price('40.00', 'USD'), $resolver->resolve($goods, '1', new Context($customer, $this->store)));
  }

  /**
   * Tests anonymous visitors with and without an anonymous customer key.
   */
  public function testAnonymous(): void {
    $anonymous = new AnonymousUserSession();
    $variation = $this->createVariation('ACME-500', '50.00');
    $this->createPriceProvider([['ACME-500', '44.00', 'WEB'], ['ACME-500', '42.00', 'C-1']]);
    $resolver = $this->container->get('commerce_price.chain_price_resolver');

    // Without a key, anonymous visitors are not sent to the provider.
    $this->assertEquals(new Price('50.00', 'USD'), $resolver->resolve($variation, '1', new Context($anonymous, $this->store)));
    $this->assertSame([], CallRecorder::calls('price'));

    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'WEB')->save();
    $this->newRequest();
    $this->assertEquals(new Price('44.00', 'USD'), $resolver->resolve($variation, '1', new Context($anonymous, $this->store)));
  }

  /**
   * Tests a provider that does not vary by customer.
   */
  public function testSharedPrices(): void {
    $anonymous = new AnonymousUserSession();
    $alice = $this->createCustomer('alice');
    $variation = $this->createVariation('ACME-550', '50.00');
    $this->createPriceProvider([['ACME-550', '48.00']], ['varies_by_customer' => FALSE]);
    $resolver = $this->container->get('commerce_price.chain_price_resolver');
    $display = ['field_name' => 'price'];

    $this->assertEquals(new Price('48.00', 'USD'), $resolver->resolve($variation, '1', new Context($alice, $this->store, NULL, $display)));
    $this->assertEquals(new Price('48.00', 'USD'), $resolver->resolve($variation, '1', new Context($anonymous, $this->store, NULL, $display)));
    // One shared answer, asked without any customer.
    $calls = CallRecorder::calls('price');
    $this->assertCount(1, $calls);
    $this->assertNull($calls[0]['customer']);
  }

  /**
   * Tests tiered prices: the quantity reaches the provider.
   */
  public function testQuantityTiers(): void {
    $customer = $this->createCustomer('gina');
    $variation = $this->createVariation('ACME-600', '10.00');
    $this->createPriceProvider([
      ['ACME-600', '9.00'],
      ['ACME-600', '8.25', '', '10'],
      ['ACME-600', '7.50', '', '100'],
    ]);
    $resolver = $this->container->get('commerce_price.chain_price_resolver');
    $context = new Context($customer, $this->store);
    $this->assertEquals(new Price('9.00', 'USD'), $resolver->resolve($variation, '9', $context));
    $this->assertEquals(new Price('8.25', 'USD'), $resolver->resolve($variation, '10.00', $context));
    $this->assertEquals(new Price('7.50', 'USD'), $resolver->resolve($variation, '250', $context));
    $this->assertSame(['9', '10', '250'], array_merge(...array_column(CallRecorder::calls('price'), 'quantities')));
  }

  /**
   * Tests that a price in the wrong currency is never used.
   */
  public function testWrongCurrencyIsRejected(): void {
    $customer = $this->createCustomer('hank');
    $variation = $this->createVariation('ACME-700', '70.00');
    $provider = $this->createPriceProvider([['ACME-700', '1.00']]);
    $configuration = $provider->getPluginConfiguration();
    $configuration['currency_code'] = 'EUR';
    $provider->setPluginConfiguration($configuration)->save();
    $price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context($customer, $this->store));
    $this->assertEquals(new Price('70.00', 'USD'), $price);
  }

  /**
   * Tests that a currency the site does not have is not requested.
   *
   * It could be neither formatted nor charged: every fragment in the batch
   * would fail. The store's currency is used, and the mistake logged.
   */
  public function testUnknownCurrencyFallsBackToStoreCurrency(): void {
    $customer = $this->createCustomer('ivy');
    $variation = $this->createVariation('ACME-800', '80.00');
    $this->createPriceProvider([['ACME-800', '60.00']]);
    \Drupal::state()->set(CurrencySwitcher::KEY, [(string) $customer->id() => 'XTS']);
    $this->assertSame('USD', $this->container->get('commerce_live_data.currency_resolver')->getCurrencyCode($customer, $this->store));
    $build = $this->container->get('commerce_live_data.fragment_builder')->build($variation, FragmentToken::price((int) $variation->id(), FALSE, 'symbol', FALSE), $customer, $this->store);
    $this->assertSame('live', $build['#status']);
  }

}
