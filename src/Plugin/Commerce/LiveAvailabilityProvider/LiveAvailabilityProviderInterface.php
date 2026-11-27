<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider;

use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginInterface;

/**
 * Fetches live per-location availability from a backend such as an ERP.
 */
interface LiveAvailabilityProviderInterface extends LiveProviderPluginInterface {

  /**
   * Fetches availability for a batch of items.
   *
   * The batch never exceeds getBatchSize(). Every request in it is for the
   * same customer and store.
   *
   * @param array<string, \Drupal\commerce_live_data\Provider\AvailabilityRequest> $requests
   *   The items to check, keyed by request key.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\AvailabilityResponse>
   *   The answers, keyed by request key. A missing key means the provider
   *   does not know the item.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the call fails as a whole.
   */
  public function fetchAvailability(array $requests): array;

}
