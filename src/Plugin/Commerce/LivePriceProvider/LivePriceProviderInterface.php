<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider;

use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginInterface;

/**
 * Fetches live prices from a backend such as an ERP.
 */
interface LivePriceProviderInterface extends LiveProviderPluginInterface {

  /**
   * Prices a batch of items.
   *
   * The batch never exceeds getBatchSize(). Every request in it is for the
   * same customer, store and currency. A price in any other currency than
   * the request's is rejected.
   *
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest> $requests
   *   The items to price, keyed by request key.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\PriceResponse>
   *   The answers, keyed by request key. A key that is missing means the
   *   provider has no price for that item (the same as a "not found"
   *   response). Prices must be in the requested currency; any other currency
   *   is rejected as an invalid response for that item.
   *
   * @throws \Drupal\remote_data_cache\Exception\RemoteCallException
   *   When the call fails as a whole: timeout, connection error, error
   *   status or a response that breaks the contract.
   */
  public function fetchPrices(array $requests): array;

}
