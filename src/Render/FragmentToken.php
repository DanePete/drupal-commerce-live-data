<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Render;

use Drupal\commerce_live_data\ProviderKind;

/**
 * Identifies one deferred fragment: a variation plus its display settings.
 *
 * The settings travel in the token itself rather than being looked up from
 * an entity display, so fragments also work for fields rendered by Views or
 * by code with ad hoc settings. Every setting is an enumeration or a small
 * bounded number, and only the canonical spelling is accepted, so a client
 * cannot multiply cache entries by rewriting tokens.
 *
 * Price: "{id}.p{strip}{currency}{catalog}", e.g. "12.p1s0".
 * Availability: "{id}.a{display}{zero}{total}t{low}m{max}", e.g.
 * "12.aq10t5m0".
 */
final class FragmentToken {

  /**
   * The price token pattern.
   */
  protected const string PRICE_PATTERN = '/^([1-9]\d{0,9})\.p([01])([scn])([01])$/';

  /**
   * The availability token pattern.
   */
  protected const string AVAILABILITY_PATTERN = '/^([1-9]\d{0,9})\.a([qs])([01])([01])t(0|[1-9]\d{0,2})m(0|[1-9]\d?)$/';

  /**
   * Currency display codes.
   */
  protected const array CURRENCY_DISPLAY = ['s' => 'symbol', 'c' => 'code', 'n' => 'none'];

  /**
   * Availability display codes.
   */
  protected const array AVAILABILITY_DISPLAY = ['q' => 'quantity', 's' => 'status'];

  /**
   * Constructs a new FragmentToken.
   *
   * @param int $variationId
   *   The product variation ID.
   * @param \Drupal\commerce_live_data\ProviderKind $kind
   *   Price or availability.
   * @param array<string, bool|int|string> $settings
   *   The display settings.
   */
  private function __construct(
    public readonly int $variationId,
    public readonly ProviderKind $kind,
    public readonly array $settings,
  ) {}

  /**
   * Creates a price token.
   */
  public static function price(int $variation_id, bool $strip_trailing_zeroes, string $currency_display, bool $show_catalog_price): self {
    if (!in_array($currency_display, self::CURRENCY_DISPLAY, TRUE)) {
      $currency_display = 'symbol';
    }
    return new self(max(1, $variation_id), ProviderKind::Price, [
      'strip_trailing_zeroes' => $strip_trailing_zeroes,
      'currency_display' => $currency_display,
      'show_catalog_price' => $show_catalog_price,
    ]);
  }

  /**
   * Creates an availability token.
   */
  public static function availability(int $variation_id, string $display, bool $show_zero, bool $show_total, int $low_threshold, int $max_locations): self {
    return new self(max(1, $variation_id), ProviderKind::Availability, [
      'display' => in_array($display, self::AVAILABILITY_DISPLAY, TRUE) ? $display : 'quantity',
      'show_zero' => $show_zero,
      'show_total' => $show_total,
      'low_threshold' => min(999, max(0, $low_threshold)),
      'max_locations' => min(99, max(0, $max_locations)),
    ]);
  }

  /**
   * Parses a token; NULL for anything but a canonical token.
   */
  public static function fromString(string $token): ?self {
    if (strlen($token) > 40) {
      return NULL;
    }
    if (preg_match(self::PRICE_PATTERN, $token, $m)) {
      $parsed = self::price((int) $m[1], $m[2] === '1', self::CURRENCY_DISPLAY[$m[3]], $m[4] === '1');
    }
    elseif (preg_match(self::AVAILABILITY_PATTERN, $token, $m)) {
      $parsed = self::availability((int) $m[1], self::AVAILABILITY_DISPLAY[$m[2]], $m[3] === '1', $m[4] === '1', (int) $m[5], (int) $m[6]);
    }
    else {
      return NULL;
    }
    return $parsed->toString() === $token ? $parsed : NULL;
  }

  /**
   * Returns the canonical token.
   */
  public function toString(): string {
    $s = $this->settings;
    if ($this->kind === ProviderKind::Price) {
      return sprintf('%d.p%d%s%d',
        $this->variationId,
        $s['strip_trailing_zeroes'] ? 1 : 0,
        (string) array_search($s['currency_display'], self::CURRENCY_DISPLAY, TRUE),
        $s['show_catalog_price'] ? 1 : 0,
      );
    }
    return sprintf('%d.a%s%d%dt%dm%d',
      $this->variationId,
      (string) array_search($s['display'], self::AVAILABILITY_DISPLAY, TRUE),
      $s['show_zero'] ? 1 : 0,
      $s['show_total'] ? 1 : 0,
      (int) $s['low_threshold'],
      (int) $s['max_locations'],
    );
  }

}
