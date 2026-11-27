<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Provider;

use Drupal\commerce_price\Price;

/**
 * A price provider's answer for one item.
 */
final class PriceResponse {

  /**
   * Constructs a new PriceResponse.
   *
   * @param \Drupal\commerce_price\Price|null $price
   *   The price, or NULL when the provider has no price for the item.
   */
  private function __construct(
    public readonly ?Price $price,
  ) {}

  /**
   * Creates a response carrying a price.
   */
  public static function found(Price $price): self {
    return new self($price);
  }

  /**
   * Creates a response saying the provider has no price for the item.
   */
  public static function notFound(): self {
    return new self(NULL);
  }

  /**
   * Whether the provider returned a price.
   */
  public function isFound(): bool {
    return $this->price !== NULL;
  }

}
