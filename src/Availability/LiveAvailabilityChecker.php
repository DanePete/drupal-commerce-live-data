<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Availability;

use Drupal\commerce\Context;
use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\LiveAvailabilityManager;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\AvailabilityCheckerInterface;
use Drupal\commerce_order\AvailabilityResult;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Refuses quantities above the live available quantity, when enforced.
 *
 * Only for availability providers with enforcement switched on. The answer
 * is the provider's current one, never a cached display. Only a definite,
 * fresh answer blocks: a provider failure, a skipped call, a stale answer,
 * an item the provider does not know, or locations whose codes match none
 * of the site's never makes an item unavailable, because Commerce removes
 * unavailable items from carts on refresh and an outage must not empty
 * customers' carts. Backorderable items are never blocked.
 */
final class LiveAvailabilityChecker implements AvailabilityCheckerInterface {

  use StringTranslationTrait;

  /**
   * Constructs a new LiveAvailabilityChecker.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected LiveAvailabilityManager $availability,
    protected LocationRepository $locations,
    protected CustomerKeyResolverInterface $customerKeys,
    protected OrganizationResolver $organizations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(OrderItemInterface $order_item): bool {
    $variation = $order_item->getPurchasedEntity();
    if (!$variation instanceof ProductVariationInterface) {
      return FALSE;
    }
    $provider = $this->providers->getAvailabilityProvider($variation);
    return $provider !== NULL && $provider->enforcesAvailability();
  }

  /**
   * {@inheritdoc}
   */
  public function check(OrderItemInterface $order_item, Context $context): AvailabilityResult {
    $variation = $order_item->getPurchasedEntity();
    if (!$variation instanceof ProductVariationInterface) {
      return AvailabilityResult::neutral();
    }
    $customer = $context->getCustomer();
    $store = $context->getStore();
    $organization = $this->organizations->fromContext($context);
    // Asked of the provider, not read from the display cache: a cached "in
    // stock" must not let more units into a cart than the ERP now has.
    $lookup = $this->availability->lookup($variation, $customer, $store, LookupPurpose::Transaction, $organization);
    $response = $lookup->response;
    if ($lookup->status !== LookupStatus::Found || $lookup->source->isStale() || $response === NULL || $response->backorderable) {
      return AvailabilityResult::neutral();
    }
    $locations = $this->locations->getLocationsFor($customer, $this->customerKeys->getCustomerKey($customer, $store, $organization), $store);
    $quantities = $this->locations->allowedQuantities($response, $locations, (string) $lookup->providerId);
    if ($quantities === NULL) {
      // The provider's codes match no location: unknown, never "none".
      return AvailabilityResult::neutral();
    }
    // Only the allowed codes count; with no locations defined, that is all.
    $available = $response->total(array_map('strval', array_keys($quantities)));
    $requested = (string) $order_item->getQuantity();
    if (!is_numeric($requested)) {
      return AvailabilityResult::neutral();
    }
    // Lines of the same item ahead of this one in the order (not combined
    // by the add to cart form, or differing in another field) take their
    // share first, so separate lines cannot sell more than the stock.
    foreach ($order_item->getOrder()?->getItems() ?? [] as $other) {
      if ($other === $order_item || ($other->id() !== NULL && (string) $other->id() === (string) $order_item->id())) {
        break;
      }
      $other_entity = $other->getPurchasedEntity();
      $other_quantity = (string) $other->getQuantity();
      if ($other_entity !== NULL && $other_entity->getEntityTypeId() === $variation->getEntityTypeId() && (string) $other_entity->id() === (string) $variation->id() && is_numeric($other_quantity)) {
        $requested = Calculator::add($requested, $other_quantity);
      }
    }
    if (Calculator::compare($available, $requested) >= 0) {
      return AvailabilityResult::neutral();
    }
    if (Calculator::compare($available, '0') <= 0) {
      return AvailabilityResult::unavailable($this->t('%label is out of stock.', ['%label' => (string) $variation->label()]), 'commerce_live_data_out_of_stock');
    }
    return AvailabilityResult::unavailable($this->t('Only @available of %label can be ordered right now.', [
      '@available' => $available,
      '%label' => (string) $variation->label(),
    ]), 'commerce_live_data_insufficient');
  }

}
