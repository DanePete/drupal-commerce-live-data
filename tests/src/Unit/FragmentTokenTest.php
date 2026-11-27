<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests fragment token encoding and strict parsing.
 */
#[CoversClass(FragmentToken::class)]
#[Group('commerce_live_data')]
final class FragmentTokenTest extends UnitTestCase {

  /**
   * Tests that tokens round-trip.
   */
  public function testRoundTrip(): void {
    $price = FragmentToken::price(42, TRUE, 'code', FALSE);
    $this->assertSame('42.p1c0', $price->toString());
    $parsed = FragmentToken::fromString('42.p1c0');
    $this->assertNotNull($parsed);
    $this->assertSame(ProviderKind::Price, $parsed->kind);
    $this->assertSame(42, $parsed->variationId);
    $this->assertSame(['strip_trailing_zeroes' => TRUE, 'currency_display' => 'code', 'show_catalog_price' => FALSE], $parsed->settings);

    $availability = FragmentToken::availability(7, 'status', FALSE, TRUE, 25, 3);
    $this->assertSame('7.as01t25m3', $availability->toString());
    $this->assertSame($availability->settings, FragmentToken::fromString('7.as01t25m3')?->settings);
  }

  /**
   * Tests that settings are clamped to their bounds.
   */
  public function testClamping(): void {
    $this->assertSame('1.aq10t999m99', FragmentToken::availability(1, 'quantity', TRUE, FALSE, 5000, 500)->toString());
    $this->assertSame('1.aq10t0m0', FragmentToken::availability(1, 'bogus', TRUE, FALSE, -1, -1)->toString());
    $this->assertSame('1.p0s0', FragmentToken::price(1, FALSE, 'bogus', FALSE)->toString());
  }

  /**
   * Tests that anything but a canonical token is refused.
   */
  #[DataProvider('invalidProvider')]
  public function testInvalid(string $token): void {
    $this->assertNull(FragmentToken::fromString($token));
  }

  /**
   * Provides invalid tokens.
   *
   * @return array<string, array{0: string}>
   *   The tokens.
   */
  public static function invalidProvider(): array {
    return [
      'empty' => [''],
      'zero id' => ['0.p0s0'],
      'leading zero id' => ['042.p0s0'],
      'leading zero threshold' => ['1.aq10t05m0'],
      'unknown currency display' => ['1.p0x0'],
      'unknown kind' => ['1.z0s0'],
      'trailing data' => ['1.p0s0x'],
      'selector injection' => ['1.p0s0"],[data-x="'],
      'html' => ['<script>alert(1)</script>'],
      'too long' => ['1.' . str_repeat('p', 50)],
      'threshold too big' => ['1.aq10t1000m0'],
      'locations too many' => ['1.aq10t0m100'],
    ];
  }

}
