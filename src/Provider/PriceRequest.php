<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Provider;

/**
 * One item a price provider is asked to price.
 *
 * Immutable. The customer key is the identifier the provider knows the
 * customer by (an ERP account number, say). It is NULL when the provider was
 * configured as not varying by customer, so that the shared cache entry is
 * exactly what the provider was asked for.
 */
final class PriceRequest {

  /**
   * Constructs a new PriceRequest.
   *
   * @param int $variationId
   *   The product variation ID.
   * @param string $sku
   *   The variation SKU (or the configured identifier the provider expects).
   * @param string $quantity
   *   The quantity, normalized (no trailing zeros), as a decimal string.
   * @param string|null $customerKey
   *   The provider's customer identifier, or NULL for a non-customer price.
   * @param string $customerHash
   *   A keyed hash of the customer key, used in cache IDs and memo keys so
   *   customer identifiers never appear in cache storage. "*" when NULL.
   * @param string $storeId
   *   The store ID.
   * @param string $storeUuid
   *   The store UUID, which is stable across environments.
   * @param string $currencyCode
   *   The currency the price must be returned in.
   */
  public function __construct(
    public readonly int $variationId,
    public readonly string $sku,
    public readonly string $quantity,
    public readonly ?string $customerKey,
    public readonly string $customerHash,
    public readonly string $storeId,
    public readonly string $storeUuid,
    public readonly string $currencyCode,
  ) {}

  /**
   * Returns the key that identifies this request across caches and memos.
   *
   * Two requests with the same key must always get the same answer.
   */
  public function key(): string {
    return implode(':', [
      $this->customerHash,
      $this->storeId,
      $this->currencyCode,
      $this->quantity,
      $this->sku,
    ]);
  }

}
