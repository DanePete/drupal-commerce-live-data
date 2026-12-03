<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\commerce_live_data_test\CallRecorder;
use Drupal\commerce_live_data_test\EventSubscriber\FragmentBreaker;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Url;
use Drupal\Tests\commerce\FunctionalJavascript\CommerceWebDriverTestBase;
use Drupal\Tests\commerce_live_data\Traits\LiveDataSetupTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the placeholders filling in a real browser.
 *
 * Every wait is on a condition (an attribute or a text appearing), never a
 * fixed delay.
 */
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class FragmentLoadingTest extends CommerceWebDriverTestBase {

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
    'key',
    'commerce_live_data',
    'commerce_live_data_test',
  ];

  /**
   * The product, with two variations.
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
    $this->placeLiveFormatters();
    // A variation select, so the customer can switch variations.
    EntityFormDisplay::load('commerce_order_item.default.add_to_cart')
      ?->setComponent('purchased_entity', ['type' => 'commerce_product_variation_title'])
        ->save();
    $this->continueAsAnonymous();
    $this->customer = $this->drupalCreateUser(['view live stock quantities']);
    $this->product = $this->createLiveProduct('Widget', ['JS-1' => '40.00', 'JS-2' => '25.00']);
    $this->createFakePriceProvider([
      ['JS-1', '31.17', (string) $this->customer->id()],
      ['JS-2', '22.22', (string) $this->customer->id()],
    ]);
    $this->createFakeAvailabilityProvider([['JS-1', 'N1', '5'], ['JS-1', 'S1', '0'], ['JS-2', 'N1', '9']]);
    CallRecorder::reset();
  }

  /**
   * Tests that price and availability load after the page, in one request.
   */
  public function testFragmentsLoad(): void {
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $variation = $this->firstVariation($this->product);
    $price = $this->waitForSettled($this->priceToken($variation));
    $this->assertStringContainsString('$31.17', $price->getText());
    $this->assertStringContainsString('$40.00', $price->getText(), 'The catalog price is shown too.');
    $this->assertNotNull($price->find('css', 'del'));
    $this->assertSame('polite', $price->getAttribute('aria-live'));

    $availability = $this->waitForSettled($this->availabilityToken($variation));
    $this->assertStringContainsString('North DC: 5 available', $availability->getText());
    $this->assertStringContainsString('South branch: Out of stock', $availability->getText());
    $this->assertStringContainsString('5 available in total', $availability->getText());

    // Both placeholders were filled by one batched provider call each.
    $this->assertCount(1, $this->calls('price'));
    $this->assertCount(1, $this->calls('availability'));
  }

  /**
   * Tests that switching variations loads the new variation's price.
   */
  public function testVariationSwitch(): void {
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $this->waitForSettled($this->priceToken($this->firstVariation($this->product)));

    $second = $this->product->getVariations()[1];
    $this->getSession()->getPage()->selectFieldOption('purchased_entity[0][variation]', (string) $second->id());
    $price = $this->waitForSettled($second->id() . '.p0s1');
    $this->assertStringContainsString('$22.22', $price->getText());
    $availability = $this->waitForSettled($second->id() . '.aq11t0m0');
    $this->assertStringContainsString('North DC: 9 available', $availability->getText());
  }

  /**
   * Tests that a listing fills every placeholder with one provider call.
   */
  public function testListingIsBatched(): void {
    $ids = [];
    $skus = [];
    foreach (['JS-3', 'JS-4', 'JS-5'] as $sku) {
      $ids[] = $this->firstVariation($this->createLiveProduct('Listed ' . $sku, [$sku => '10.00']))->id();
      $skus[] = $sku;
    }
    $this->drupalLogin($this->customer);
    $this->drupalGet(Url::fromRoute('commerce_live_data_test.listing', ['ids' => implode(',', $ids)]));
    foreach ($ids as $id) {
      $this->waitForSettled($id . '.p0s1');
    }
    $calls = $this->calls('price');
    $this->assertCount(1, $calls, 'One provider call for the whole listing.');
    $this->assertEqualsCanonicalizing($skus, $calls[0]['skus']);
  }

  /**
   * Tests the message shown when the fragment request fails.
   */
  public function testRequestFailure(): void {
    $this->container->get('state')->set(FragmentBreaker::KEY, TRUE);
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $price = $this->waitForSettled($this->priceToken($this->firstVariation($this->product)));
    $this->assertTrue($price->hasClass('commerce-live-data--failed'));
    $this->assertStringContainsString('Your price could not be loaded. It is checked again in your cart.', $price->getText());
    $this->assertStringNotContainsString('Loading your price', $price->getText());
  }

  /**
   * Tests the fallback the server renders during a provider outage.
   */
  public function testProviderOutage(): void {
    $this->container->get('state')->set('commerce_live_data_test.price_failure', TRUE);
    $this->drupalLogin($this->customer);
    $this->drupalGet($this->product->toUrl());
    $price = $this->waitForSettled($this->priceToken($this->firstVariation($this->product)));
    $this->assertStringContainsString('$40.00', $price->getText());
    $this->assertStringContainsString('Your price could not be checked just now', $price->getText());
  }

  /**
   * Waits until a placeholder has settled, and returns it.
   */
  protected function waitForSettled(string $token): NodeElement {
    $element = $this->assertSession()->waitForElement('css', '[data-commerce-live-data-slot="' . $token . '"][aria-busy="false"]');
    $this->assertNotNull($element, 'The placeholder for ' . $token . ' settled.');
    return $element;
  }

  /**
   * Returns the recorded provider calls of a kind.
   *
   * @return list<array{kind: string, skus: list<string>, quantities: list<string>, customer: string|null}>
   *   The calls.
   */
  protected function calls(string $kind): array {
    $this->container->get('state')->resetCache();
    return CallRecorder::calls($kind);
  }

}
