<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Provider;

use Drupal\commerce_price\Calculator;

/**
 * An availability provider's answer for one item.
 *
 * Quantities are decimal strings keyed by the provider's location code.
 * Negative quantities (an oversold location) are clamped to zero: the
 * storefront has nothing to offer there either way.
 */
final class AvailabilityResponse {

  /**
   * The quantities available, keyed by location code.
   *
   * @var array<string, string>
   */
  public readonly array $quantities;

  /**
   * Constructs a new AvailabilityResponse.
   *
   * @param bool $found
   *   Whether the provider knows the item at all.
   * @param array<string|int, string|int|float> $quantities
   *   The quantities available, keyed by location code.
   * @param bool $backorderable
   *   Whether the item can be ordered when nothing is available.
   *
   * @throws \InvalidArgumentException
   *   When a location code or quantity is malformed.
   */
  public function __construct(
    public readonly bool $found,
    array $quantities = [],
    public readonly bool $backorderable = FALSE,
  ) {
    $normalized = [];
    foreach ($quantities as $code => $quantity) {
      $code = (string) $code;
      if ($code === '' || mb_strlen($code) > 64) {
        throw new \InvalidArgumentException('A location code must be 1 to 64 characters.');
      }
      $normalized[$code] = self::normalizeQuantity($quantity);
    }
    $this->quantities = $found ? $normalized : [];
  }

  /**
   * Creates a response saying the provider does not know the item.
   */
  public static function notFound(): self {
    return new self(FALSE);
  }

  /**
   * Normalizes a quantity to a non-negative decimal string.
   *
   * @throws \InvalidArgumentException
   *   When the value is not a finite number.
   */
  public static function normalizeQuantity(string|int|float $quantity): string {
    if (is_float($quantity)) {
      if (!is_finite($quantity)) {
        throw new \InvalidArgumentException('A quantity must be a finite number.');
      }
      $quantity = sprintf('%.6F', $quantity);
    }
    $quantity = trim((string) $quantity);
    if (!preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $quantity)) {
      throw new \InvalidArgumentException('A quantity must be a decimal number.');
    }
    if (str_starts_with($quantity, '-')) {
      return '0';
    }
    return Calculator::trim($quantity);
  }

  /**
   * Returns the total available across the given locations.
   *
   * @param string[]|null $codes
   *   The location codes to include, or NULL for all of them.
   */
  public function total(?array $codes = NULL): string {
    $total = '0';
    foreach ($this->quantities as $code => $quantity) {
      // PHP keeps a numeric code such as "10" as the integer key 10.
      if ($codes === NULL || in_array((string) $code, $codes, TRUE)) {
        $total = Calculator::add($total, $quantity);
      }
    }
    return Calculator::trim($total);
  }

  /**
   * Whether any location has stock.
   *
   * This is what decides the cache TTL: an in-stock answer gets the short
   * positive TTL so it cannot outlive a real drop to zero.
   */
  public function isInStock(): bool {
    foreach ($this->quantities as $quantity) {
      if (Calculator::compare($quantity, '0') > 0) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
