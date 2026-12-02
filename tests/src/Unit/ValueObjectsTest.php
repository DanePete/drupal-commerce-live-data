<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\commerce_live_data\Lookup\PriceLookup;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_live_data\Provider\PriceRequest;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the provider request, response and lookup value objects.
 */
#[CoversClass(AvailabilityResponse::class)]
#[CoversClass(PriceRequest::class)]
#[CoversClass(PriceLookup::class)]
#[Group('commerce_live_data')]
final class ValueObjectsTest extends UnitTestCase {

  /**
   * Tests quantity normalization.
   */
  #[DataProvider('quantityProvider')]
  public function testNormalizeQuantity(string|int|float $input, string $expected): void {
    $this->assertSame($expected, AvailabilityResponse::normalizeQuantity($input));
  }

  /**
   * Provides quantities and their normal form.
   *
   * @return array<string, array{0: string|int|float, 1: string}>
   *   The cases.
   */
  public static function quantityProvider(): array {
    return [
      'integer' => [12, '12'],
      'string' => ['12', '12'],
      'decimal' => ['2.500', '2.5'],
      'float' => [0.25, '0.25'],
      'zero' => ['0.000', '0'],
      'negative clamps to zero' => [-3, '0'],
      'negative decimal' => ['-0.5', '0'],
      'whitespace' => [' 7 ', '7'],
    ];
  }

  /**
   * Tests that malformed quantities and codes are refused.
   */
  #[DataProvider('invalidQuantityProvider')]
  public function testInvalidQuantity(string|float $input): void {
    $this->expectException(\InvalidArgumentException::class);
    AvailabilityResponse::normalizeQuantity($input);
  }

  /**
   * Provides invalid quantities.
   *
   * @return array<string, array{0: string|float}>
   *   The cases.
   */
  public static function invalidQuantityProvider(): array {
    return [
      'words' => ['lots'],
      'exponent' => ['1e5'],
      'infinite' => [INF],
      'not a number' => [NAN],
      'empty' => [''],
      'too long' => [str_repeat('9', 20)],
    ];
  }

  /**
   * Tests totals and the in-stock rule.
   */
  public function testTotals(): void {
    $response = new AvailabilityResponse(TRUE, ['N1' => '3', 'S1' => '0.5', 'E1' => 0]);
    $this->assertSame('3.5', $response->total());
    $this->assertSame('0.5', $response->total(['S1', 'X']));
    $this->assertSame('0', $response->total([]));
    $this->assertTrue($response->isInStock());
    $this->assertFalse((new AvailabilityResponse(TRUE, ['N1' => 0]))->isInStock());
    $this->assertFalse(AvailabilityResponse::notFound()->isInStock());
    $this->assertSame([], (new AvailabilityResponse(FALSE, ['N1' => '9']))->quantities, 'An unknown item has no quantities.');
  }

  /**
   * Tests totals over numeric location codes, such as warehouse numbers.
   *
   * PHP turns the array key "10" into the integer 10; a total over the codes
   * "10" and "20" must still count them (Commerce Stock location IDs and
   * many ERP warehouse numbers are numeric).
   */
  public function testTotalsWithNumericCodes(): void {
    $response = new AvailabilityResponse(TRUE, ['10' => '3', '20' => '2', 'N1' => '4', '007' => '1']);
    $this->assertSame('5', $response->total(['10', '20']));
    $this->assertSame('1', $response->total(['007']));
    $this->assertSame('10', $response->total(['10', '20', 'N1', '007']));
  }

  /**
   * Tests that a location code must be sane.
   */
  public function testInvalidLocationCode(): void {
    $this->expectException(\InvalidArgumentException::class);
    new AvailabilityResponse(TRUE, [str_repeat('x', 65) => '1']);
  }

  /**
   * Tests that request keys separate everything that changes the answer.
   */
  public function testRequestKeys(): void {
    $base = new PriceRequest(1, 'SKU-1', '1', 'C-1', 'hashA', '1', 'uuid', 'USD');
    $this->assertNotSame($base->key(), (new PriceRequest(1, 'SKU-1', '2', 'C-1', 'hashA', '1', 'uuid', 'USD'))->key());
    $this->assertNotSame($base->key(), (new PriceRequest(1, 'SKU-1', '1', 'C-2', 'hashB', '1', 'uuid', 'USD'))->key());
    $this->assertNotSame($base->key(), (new PriceRequest(1, 'SKU-1', '1', 'C-1', 'hashA', '2', 'uuid', 'USD'))->key());
    $this->assertNotSame($base->key(), (new PriceRequest(1, 'SKU-1', '1', 'C-1', 'hashA', '1', 'uuid', 'EUR'))->key());
    $this->assertNotSame($base->key(), (new PriceRequest(1, 'SKU-2', '1', 'C-1', 'hashA', '1', 'uuid', 'USD'))->key());
    $this->assertStringNotContainsString('C-1', $base->key(), 'Keys carry the hash, not the customer key.');
  }

  /**
   * Tests how long a render of a lookup may be cached.
   */
  public function testMaxAge(): void {
    $this->assertSame(40, (new PriceLookup(LookupStatus::Found, expiresAt: 1040))->maxAge(1000));
    $this->assertSame(0, (new PriceLookup(LookupStatus::Found, expiresAt: 900))->maxAge(1000), 'Never negative.');
    $this->assertSame(0, (new PriceLookup(LookupStatus::Failed, expiresAt: 5000))->maxAge(1000), 'Failures are never cached.');
    $this->assertSame(0, (new PriceLookup(LookupStatus::Skipped))->maxAge(1000));
    $this->assertSame(-1, PriceLookup::notApplicable()->maxAge(1000), 'Without live data, tags decide.');
  }

}
