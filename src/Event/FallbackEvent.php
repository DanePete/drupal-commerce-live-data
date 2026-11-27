<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\remote_data_cache\FailureReason;

/**
 * Reports that live data was unavailable and a fallback was used.
 *
 * For transactions it is dispatched once per order refresh, with the order,
 * so a site can for example put the order on hold or alert finance.
 */
final class FallbackEvent extends Event {

  /**
   * Constructs a new FallbackEvent.
   *
   * @param \Drupal\commerce_live_data\ProviderKind $kind
   *   The kind of data that was unavailable.
   * @param string $providerId
   *   The provider config entity ID.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   Display or transaction.
   * @param \Drupal\remote_data_cache\FailureReason $reason
   *   Why the provider produced no data.
   * @param string[] $skus
   *   The affected SKUs.
   * @param \Drupal\commerce_order\Entity\OrderInterface|null $order
   *   The order being priced, for transaction fallbacks during a refresh.
   * @param bool $kept
   *   TRUE when items kept their last live price instead of the catalog
   *   price (the "keep last" policy).
   */
  public function __construct(
    public readonly ProviderKind $kind,
    public readonly string $providerId,
    public readonly LookupPurpose $purpose,
    public readonly FailureReason $reason,
    public readonly array $skus,
    public readonly ?OrderInterface $order = NULL,
    public readonly bool $kept = FALSE,
  ) {}

}
