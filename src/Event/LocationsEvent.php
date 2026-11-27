<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Session\AccountInterface;

/**
 * Lets modules filter and order the locations a customer sees.
 *
 * The result decides both what is displayed and which quantities count when
 * availability is enforced, so a location removed here cannot be bought from.
 * It must depend only on the account, the customer key and the store: the
 * rendered output is cached per customer key.
 */
final class LocationsEvent extends Event {

  /**
   * Constructs a new LocationsEvent.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The customer.
   * @param string|null $customerKey
   *   The customer key, or NULL.
   * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
   *   The store.
   * @param \Drupal\commerce_live_data\LiveLocation[] $locations
   *   The locations, in display order, keyed by code.
   */
  public function __construct(
    public readonly AccountInterface $account,
    public readonly ?string $customerKey,
    public readonly ?StoreInterface $store,
    protected array $locations,
  ) {}

  /**
   * Returns the locations, in display order, keyed by code.
   *
   * @return \Drupal\commerce_live_data\LiveLocation[]
   *   The locations.
   */
  public function getLocations(): array {
    return $this->locations;
  }

  /**
   * Replaces the locations.
   *
   * @param \Drupal\commerce_live_data\LiveLocation[] $locations
   *   The locations, in display order.
   */
  public function setLocations(array $locations): void {
    $keyed = [];
    foreach ($locations as $location) {
      $keyed[$location->code] = $location;
    }
    $this->locations = $keyed;
  }

}
