<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Controller\FragmentController;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the fragment endpoint: isolation between customers and caching.
 */
#[CoversClass(FragmentController::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class FragmentEndpointTest extends LiveDataBrowserTestBase {

  /**
   * The product.
   */
  protected ProductInterface $product;

  /**
   * Customer A.
   */
  protected UserInterface $alice;

  /**
   * Customer B.
   */
  protected UserInterface $bob;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogout();
    $this->alice = $this->drupalCreateUser();
    $this->bob = $this->drupalCreateUser();
    $this->product = $this->createLiveProduct('Widget', ['FE-1' => '40.00']);
    $this->createFakePriceProvider([
      ['FE-1', '31.17', (string) $this->alice->id()],
      ['FE-1', '36.83', (string) $this->bob->id()],
      ['FE-1', '39.00', 'WEB'],
    ]);
  }

  /**
   * Tests that one customer can never see another customer's price.
   */
  public function testCustomersNeverSeeEachOthersPrices(): void {
    $url = $this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))]);

    $this->drupalLogin($this->alice);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$31.17');
    $this->assertSession()->responseNotContains('$36.83');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    // Served again from the dynamic page cache, for Alice.
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->assertSession()->responseContains('$31.17');
    $this->assertCount(1, $this->providerCalls('price'));

    // The same URL, now for Bob: Bob's own price, never Alice's cached one.
    $this->drupalLogout();
    $this->drupalLogin($this->bob);
    $this->drupalGet($url);
    $this->assertSession()->responseContains('$36.83');
    $this->assertSession()->responseNotContains('$31.17');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');

    // No request parameter can choose the customer.
    $alice = (string) $this->alice->id();
    foreach (['customer' => $alice, 'uid' => $alice, 'user' => $alice] as $name => $value) {
      $this->drupalGet($this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))], [$name => $value]));
      $this->assertSession()->responseContains('$36.83');
      $this->assertSession()->responseNotContains('$31.17');
    }

    // Customers' fragments are never cacheable by a shared cache.
    $cache_control = (string) $this->getSession()->getResponseHeader('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('no-cache', $cache_control);
    $this->assertSession()->responseHeaderContains('X-Robots-Tag', 'noindex');
  }

  /**
   * Tests anonymous fragments and the internal page cache.
   */
  public function testAnonymousFragmentsBypassThePageCache(): void {
    $this->config('commerce_live_data.settings')->set('anonymous.customer_key', 'WEB')->save();
    $url = $this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))]);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$39.00');
    // The internal page cache ignores max-age, so it must never store these.
    $this->drupalGet($url);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->assertSession()->responseContains('$39.00');
  }

  /**
   * Tests the out-of-band swap markup and token validation.
   */
  public function testMarkupAndValidation(): void {
    $this->drupalLogin($this->alice);
    $variation = $this->firstVariation($this->product);
    $token = $this->priceToken($variation);
    $this->drupalGet($this->fragmentUrl([$token, 'garbage', '1.p9s9', '<script>']));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('data-hx-swap-oob="innerHTML:[data-commerce-live-data-slot=&quot;' . $token . '&quot;]"');
    $this->assertSession()->responseNotContains('<script>');
    $this->assertSame(1, substr_count($this->getSession()->getPage()->getContent(), 'data-hx-swap-oob'));

    // No tokens at all: an empty, harmless answer.
    $this->drupalGet($this->fragmentUrl([]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStringNotContainsString('data-hx-swap-oob', $this->getSession()->getPage()->getContent());
  }

  /**
   * Tests that variations the visitor cannot view are left out.
   */
  public function testUnviewableVariationsAreLeftOut(): void {
    $hidden = $this->createLiveProduct('Hidden', ['FE-2' => '50.00']);
    $hidden->setUnpublished()->save();
    $this->drupalLogin($this->alice);
    $this->drupalGet($this->fragmentUrl([
      $this->priceToken($this->firstVariation($hidden)),
      $this->priceToken($this->firstVariation($this->product)),
    ]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseNotContains('$50.00');
    $this->assertSession()->responseContains('$31.17');
  }

  /**
   * Tests that the number of fragments per request is capped.
   */
  public function testBatchCap(): void {
    $this->config('commerce_live_data.settings')->set('fragments.batch_size', 2)->save();
    $tokens = [];
    foreach (['FE-3', 'FE-4', 'FE-5'] as $sku) {
      $tokens[] = $this->priceToken($this->firstVariation($this->createLiveProduct('Bulk ' . $sku, [$sku => '10.00'])));
    }
    $this->drupalLogin($this->alice);
    $this->drupalGet($this->fragmentUrl($tokens));
    $this->assertSame(2, substr_count($this->getSession()->getPage()->getContent(), 'data-hx-swap-oob'));
  }

  /**
   * Tests that a fallback fragment is never cached.
   */
  public function testFallbackIsNotCached(): void {
    $this->container->get('state')->set('commerce_live_data_test.price_failure', TRUE);
    $this->drupalLogin($this->alice);
    $url = $this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))]);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$40.00');
    $this->assertSession()->pageTextContains('Your price could not be checked just now');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');

    // Recovery shows the live price at once.
    $this->container->get('state')->set('commerce_live_data_test.price_failure', FALSE);
    $this->drupalGet($url);
    $this->assertSession()->responseContains('$31.17');
  }

  /**
   * Tests that a token cannot widen what the site shows.
   *
   * The display mode travels in the token, which the client can edit. Exact
   * quantities per location need a permission whatever the token asks for.
   */
  public function testQuantitiesNeedPermission(): void {
    $variation = $this->firstVariation($this->product);
    $this->createFakeAvailabilityProvider([['FE-1', 'N1', '7']]);
    $url = $this->fragmentUrl([$variation->id() . '.aq11t0m0']);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('7 available');
    $this->assertSession()->pageTextContains('In stock');

    $this->drupalLogin($this->alice);
    $this->drupalGet($url);
    $this->assertSession()->pageTextNotContains('7 available');

    $this->drupalLogin($this->drupalCreateUser(['view live stock quantities']));
    $this->drupalGet($url);
    $this->assertSession()->pageTextContains('North DC: 7 available');
  }

  /**
   * Tests that only the canonical token list is cached.
   *
   * Every order and repetition of the same tokens would otherwise be its own
   * dynamic page cache entry, and its own provider calls.
   */
  public function testOnlyCanonicalListsAreCached(): void {
    $tokens = [
      $this->priceToken($this->firstVariation($this->product)),
      $this->priceToken($this->firstVariation($this->createLiveProduct('Gadget', ['FE-2' => '20.00']))),
    ];
    sort($tokens, SORT_STRING);
    $this->drupalLogin($this->alice);
    $this->drupalGet($this->fragmentUrl($tokens));
    $this->drupalGet($this->fragmentUrl($tokens));
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');

    $reordered = $this->fragmentUrl(array_reverse($tokens));
    $this->drupalGet($reordered);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('$31.17');
    $this->drupalGet($reordered);
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->drupalGet($this->fragmentUrl([$tokens[0], $tokens[0]]));
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Dynamic-Cache', 'HIT');
  }

  /**
   * Tests the per-visitor request limit.
   */
  public function testFloodLimit(): void {
    $this->config('commerce_live_data.settings')->set('fragments.flood_limit', 2)->save();
    $token = $this->priceToken($this->firstVariation($this->product));
    $this->drupalLogin($this->alice);
    // Different lists, so each request reaches the controller.
    $this->drupalGet($this->fragmentUrl([$token]));
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($this->fragmentUrl([$token, 'a']));
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($this->fragmentUrl([$token, 'b']));
    $this->assertSession()->statusCodeEquals(429);

    // The limit is per visitor.
    $this->drupalLogin($this->bob);
    $this->drupalGet($this->fragmentUrl([$token, 'c']));
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests that the endpoint is read-only and needs product view access.
   */
  public function testAccess(): void {
    $url = $this->fragmentUrl([$this->priceToken($this->firstVariation($this->product))]);
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    Role::load(RoleInterface::ANONYMOUS_ID)?->revokePermission('view commerce_product')->save();
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->alice);
    $response = $this->getHttpClient()->request('POST', $url->setAbsolute()->toString(), [
      'http_errors' => FALSE,
      'cookies' => $this->getSessionCookies(),
    ]);
    $this->assertSame(405, $response->getStatusCode());
  }

}
