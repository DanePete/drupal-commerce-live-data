<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Functional;

use Drupal\commerce_live_data\Controller\DataController;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Url;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the JSON endpoint for headless front ends.
 */
#[CoversClass(DataController::class)]
#[Group('commerce_live_data')]
#[RunTestsInSeparateProcesses]
final class DataEndpointTest extends LiveDataBrowserTestBase {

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
    $this->alice = $this->drupalCreateUser(['view live stock quantities']);
    $this->bob = $this->drupalCreateUser(['view live stock quantities']);
    $this->product = $this->createLiveProduct('Widget', ['DE-1' => '40.00']);
    $this->createFakePriceProvider([
      ['DE-1', '31.17', (string) $this->alice->id()],
      ['DE-1', '36.83', (string) $this->bob->id()],
    ]);
    $this->createFakeAvailabilityProvider([['DE-1', 'N1', '5'], ['DE-1', 'S1', '0']]);
  }

  /**
   * Tests the data, and that customers never see each other's.
   */
  public function testData(): void {
    $id = (string) $this->firstVariation($this->product)->id();
    $url = $this->dataUrl($id);

    $this->drupalLogin($this->alice);
    $alice = $this->getJson($url);
    $this->assertSame([
      'status' => 'live',
      'formatted' => '$31.17',
      'notice' => NULL,
      'amount' => '31.17',
      'currency_code' => 'USD',
      'catalog_amount' => '40',
      'catalog_currency_code' => 'USD',
    ], $alice['items'][$id]['price']);
    $this->assertSame('in_stock', $alice['items'][$id]['availability']['status']);
    $this->assertSame('5', $alice['items'][$id]['availability']['total']);
    $this->assertSame([
      ['code' => 'N1', 'label' => 'North DC', 'available' => '5', 'state' => 'in'],
      ['code' => 'S1', 'label' => 'South branch', 'available' => '0', 'state' => 'out'],
    ], $alice['items'][$id]['availability']['locations']);
    $this->assertCount(1, $this->providerCalls('price'));
    $this->assertCount(1, $this->providerCalls('availability'));
    $this->assertSession()->responseHeaderContains('Content-Type', 'application/json');

    // The same URL for Bob: Bob's own price, never Alice's cached one.
    $this->drupalLogout();
    $this->drupalLogin($this->bob);
    $bob = $this->getJson($url);
    $this->assertSame('36.83', $bob['items'][$id]['price']['amount']);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    $this->assertSame('36.83', $this->getJson($url)['items'][$id]['price']['amount']);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');

    // No request parameter can choose the customer.
    $this->assertSame('36.83', $this->getJson($this->dataUrl($id, ['uid' => (string) $this->alice->id()]))['items'][$id]['price']['amount']);

    // Anonymous visitors without a customer key get the catalog price, and
    // the response stays out of the page cache.
    $this->drupalLogout();
    $anonymous = $this->getJson($url);
    $this->assertSame('catalog', $anonymous['items'][$id]['price']['status']);
    $this->assertSame('40', $anonymous['items'][$id]['price']['amount'], 'Amounts are trimmed decimals on every database.');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $this->getJson($url);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
  }

  /**
   * Tests that quantities are only given to those allowed to see them.
   */
  public function testQuantitiesNeedPermission(): void {
    $id = (string) $this->firstVariation($this->product)->id();
    $this->drupalLogin($this->drupalCreateUser());
    $availability = $this->getJson($this->dataUrl($id))['items'][$id]['availability'];
    $this->assertSame('in_stock', $availability['status']);
    $this->assertNull($availability['total']);
    $this->assertSame([NULL, NULL], array_column($availability['locations'], 'available'));
    $this->assertSame(['in', 'out'], array_column($availability['locations'], 'state'));
  }

  /**
   * Tests access per variation and malformed input.
   */
  public function testAccessAndInput(): void {
    $hidden = $this->createLiveProduct('Hidden', ['DE-2' => '50.00']);
    $hidden->setUnpublished()->save();
    $visible = (string) $this->firstVariation($this->product)->id();
    $this->drupalLogin($this->alice);

    $data = $this->getJson($this->dataUrl($this->firstVariation($hidden)->id() . ',' . $visible));
    // JSON object keys that look like integers decode to integers.
    $this->assertSame([(int) $visible], array_keys($data['items']), 'Variations the customer may not view are left out.');

    foreach (['', 'abc', '-1', '0', '999999'] as $items) {
      $this->assertSame([], $this->getJson($this->dataUrl($items))['items']);
      $this->assertSession()->statusCodeEquals(200);
    }

    // A reordered or padded list is answered but never cached.
    $this->getJson($this->dataUrl($visible . ',' . $visible));
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->getJson($this->dataUrl($visible . ',' . $visible));
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Dynamic-Cache', 'HIT');
  }

  /**
   * Returns the data endpoint URL.
   *
   * @param string $items
   *   The variation IDs, comma-separated.
   * @param array<string, string> $extra
   *   Extra query parameters.
   */
  protected function dataUrl(string $items, array $extra = []): Url {
    return Url::fromRoute('commerce_live_data.data', [], ['query' => ['items' => $items] + $extra]);
  }

  /**
   * Requests a URL and decodes its JSON.
   *
   * @return array<string, mixed>
   *   The decoded response.
   */
  protected function getJson(Url $url): array {
    $body = $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($body, TRUE);
    $this->assertIsArray($data);
    return $data;
  }

}
