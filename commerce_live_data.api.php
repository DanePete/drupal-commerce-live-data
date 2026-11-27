<?php

/**
 * @file
 * Hooks and events provided by Commerce Live Data.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the live price provider plugin definitions.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_commerce_live_price_provider_info_alter(array &$definitions): void {
  // Replace the reference HTTP provider with a subclass that speaks an
  // ERP's own protocol.
  $definitions['http_json']['class'] = '\Drupal\my_module\Plugin\Commerce\LivePriceProvider\MyErpPriceProvider';
}

/**
 * Alters the live availability provider plugin definitions.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_commerce_live_availability_provider_info_alter(array &$definitions): void {
  unset($definitions['fake']);
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * @defgroup commerce_live_data_events Commerce Live Data events
 * @{
 * Events dispatched by Commerce Live Data.
 *
 * The event names are constants on
 * \Drupal\commerce_live_data\Event\LiveDataEvents:
 *
 * - PRICE_CURRENCY (\Drupal\commerce_live_data\Event\PriceCurrencyEvent):
 *   choose the currency live prices are requested in, for multi-currency
 *   stores, and add the cache contexts the choice depends on (for example
 *   the cookie or session value a currency switcher sets). The store's
 *   default currency is used otherwise.
 * - CUSTOMER_KEY (\Drupal\commerce_live_data\Event\CustomerKeyEvent): choose
 *   the customer key an account is priced under, for example an
 *   organization's account number. The same resolver feeds the
 *   'commerce_live_data_customer' cache context, so the key must depend only
 *   on the account, store and organization the event carries. The
 *   organization (Commerce 4) is the order's for carts and orders, and the
 *   current one for displays; it is NULL on Commerce 3.
 * - PRICE_RESPONSE and AVAILABILITY_RESPONSE (PriceResponseEvent,
 *   AvailabilityResponseEvent): adjust fresh provider answers before they
 *   are cached and used, for example to apply a price group's discount.
 *   Prices are rounded to the currency afterwards. Subscribers run
 *   inside the guarded remote call, so an exception thrown by one counts as
 *   a failed provider call: contained, logged and fed to the breaker.
 * - LOCATIONS (LocationsEvent): filter and order the locations a customer
 *   sees, for example to put the home branch first. Subscribing makes
 *   availability fragments vary by customer.
 * - FALLBACK (FallbackEvent): live data was unavailable and catalog data (or
 *   an item's last live price) was used. Transaction fallbacks carry the
 *   order, so a subscriber can alert someone or move it to a workflow state
 *   of the site's own (Commerce's default workflow has no "on hold").
 * - RemoteDataEvents::CIRCUIT_STATE (CircuitStateEvent, in the remote data
 *   component): a provider's circuit opened or closed. The event carries the
 *   remote source; for this module it is the provider entity.
 * - HTTP_REQUEST and HTTP_RESPONSE (HttpRequestEvent, HttpResponseEvent):
 *   adapt the reference HTTP JSON providers' request body, headers and
 *   response shape to an ERP without writing a plugin.
 *
 * Example subscriber that prices users by an organization's account number:
 * @code
 * final class OrganizationCustomerKey implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [LiveDataEvents::CUSTOMER_KEY => 'onCustomerKey'];
 *   }
 *
 *   public function onCustomerKey(CustomerKeyEvent $event): void {
 *     // On Commerce 4, price for the organization the order or visitor
 *     // belongs to; on Commerce 3, for the user's own organization.
 *     $account_number = $event->organization !== NULL
 *       ? $this->organizations->accountNumberOf($event->organization)
 *       : $this->organizations->accountNumberFor($event->account);
 *     $event->setCustomerKey($account_number);
 *   }
 *
 * }
 * @endcode
 * @}
 */
