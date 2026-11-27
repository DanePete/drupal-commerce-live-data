<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

/**
 * Events dispatched by Commerce Live Data.
 *
 * @see commerce_live_data.api.php
 */
final class LiveDataEvents {

  /**
   * Alters the customer key sent to providers for an account.
   *
   * Use it to price by organization, price group or a session-selected
   * ship-to account. The key must depend only on what the event carries,
   * because the same resolver feeds the customer cache context.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\CustomerKeyEvent
   */
  public const string CUSTOMER_KEY = 'commerce_live_data.customer_key';

  /**
   * Chooses the currency live prices are requested in.
   *
   * For multi-currency stores. The subscriber also names the cache contexts
   * the currency depends on.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\PriceCurrencyEvent
   */
  public const string PRICE_CURRENCY = 'commerce_live_data.price_currency';

  /**
   * Alters fresh price answers before they are cached or used.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\PriceResponseEvent
   */
  public const string PRICE_RESPONSE = 'commerce_live_data.price_response';

  /**
   * Alters fresh availability answers before they are cached or used.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\AvailabilityResponseEvent
   */
  public const string AVAILABILITY_RESPONSE = 'commerce_live_data.availability_response';

  /**
   * Filters and orders the locations shown to a customer.
   *
   * Use it to put the customer's home branch first or hide locations the
   * customer cannot buy from.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\LocationsEvent
   */
  public const string LOCATIONS = 'commerce_live_data.locations';

  /**
   * Reports that live data was unavailable and a fallback was used.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\FallbackEvent
   */
  public const string FALLBACK = 'commerce_live_data.fallback';

  /**
   * Alters the JSON request the reference HTTP providers send.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\HttpRequestEvent
   */
  public const string HTTP_REQUEST = 'commerce_live_data.http_request';

  /**
   * Normalizes a decoded JSON response into the documented contract.
   *
   * @Event
   *
   * @see \Drupal\commerce_live_data\Event\HttpResponseEvent
   */
  public const string HTTP_RESPONSE = 'commerce_live_data.http_response';

}
