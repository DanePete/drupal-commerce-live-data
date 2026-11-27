<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Provider;

/**
 * One item an availability provider is asked about.
 *
 * Immutable. See PriceRequest for the meaning of the customer key and hash.
 */
final class AvailabilityRequest {

  /**
   * Constructs a new AvailabilityRequest.
   *
   * @param int $variationId
   *   The product variation ID.
   * @param string $sku
   *   The variation SKU.
   * @param string|null $customerKey
   *   The provider's customer identifier, or NULL when availability does not
   *   vary by customer.
   * @param string $customerHash
   *   A keyed hash of the customer key; "*" when NULL.
   * @param string $storeId
   *   The store ID.
   * @param string $storeUuid
   *   The store UUID.
   */
  public function __construct(
    public readonly int $variationId,
    public readonly string $sku,
    public readonly ?string $customerKey,
    public readonly string $customerHash,
    public readonly string $storeId,
    public readonly string $storeUuid,
  ) {}

  /**
   * Returns the key that identifies this request across caches and memos.
   */
  public function key(): string {
    return implode(':', [$this->customerHash, $this->storeId, $this->sku]);
  }

}
